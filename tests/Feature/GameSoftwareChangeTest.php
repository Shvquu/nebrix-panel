<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use Nebrix\Auth\User;
use Nebrix\Core\Config;
use Nebrix\Game\GameRepository;
use Nebrix\Game\GameVariantRepository;
use Nebrix\Game\SoftwareChangeJob;
use Nebrix\Game\SoftwareChangeService;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Live\LiveStatus;
use Nebrix\Live\Mods\ModInstaller;
use Nebrix\Live\TrackedTasks;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\ServiceRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakePterodactyl;
use Nebrix\Tests\Support\MarketingTestHelpers;

/**
 * "Change software" of a game server (fake Pterodactyl panel 1.x and 2.x,
 * tested against a mock only): choices, confirmation, the queued job
 * (PATCH startup with the variant's egg, image and variables, then the
 * reinstall), the task in the live status until the reinstall ends, the
 * mod loader following the new variant, refusal while tasks run, failures
 * and permissions (owner, team members, customer group, staff).
 */
final class GameSoftwareChangeTest extends FeatureTestCase
{
    use MarketingTestHelpers;

    private FakeHttp $http;

    private FakePterodactyl $panel;

    private User $owner;

    private int $service;

    /** @var array<string, int> */
    private array $variants = [];

    private function setUpServer(int $version = 1): void
    {
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:00'));
        $this->http = new FakeHttp();
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $this->panel = (new FakePterodactyl($this->http, $version))
            ->egg(5, 'Vanilla Minecraft', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21'], ['VANILLA_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar'])
            ->egg(6, 'Paper', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21'], ['MINECRAFT_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar'])
            ->egg(7, 'Forge Minecraft', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21', 'Java 17' => 'ghcr.io/pterodactyl/yolks:java_17'], ['MC_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar']);
        $integration = $container->get(IntegrationRepository::class)->create('pterodactyl', 'Games', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true, 'api_version' => (string) $version], ['application_api_key' => 'ptla_' . str_repeat('a', 40), 'client_api_key' => 'ptlc_' . str_repeat('b', 40)]);
        $games = $container->get(GameRepository::class);
        $game = $games->save(null, ['slug' => 'minecraft', 'name' => 'Minecraft', 'is_active' => 1, 'sort_order' => 0, 'nest_id' => 1, 'egg_id' => 5, 'environment' => '{"VANILLA_VERSION": "1.21.1"}', 'mods_enabled' => 1, 'mod_loader' => 'paper']);
        $rust = $games->save(null, ['slug' => 'rust', 'name' => 'Rust', 'is_active' => 1, 'sort_order' => 1, 'egg_id' => 12]);
        $repo = $container->get(GameVariantRepository::class);
        $add = static fn (int $gameId, int $egg, string $name, array $extra = []): int => $repo->save(null, $extra + [
            'game_id' => $gameId, 'integration_id' => $integration, 'nest_id' => 1, 'egg_id' => $egg, 'name' => $name, 'sort' => $egg, 'is_default' => 0, 'active' => 1, 'available' => 1, 'egg_name' => $name,
        ]);
        $this->variants = [
            'Vanilla' => $add($game, 5, 'Vanilla', ['is_default' => 1]),
            'Paper' => $add($game, 6, 'Paper', ['mod_loader' => 'paper']),
            'Forge' => $add($game, 7, 'Forge', ['min_memory_mb' => 8192, 'docker_image' => 'ghcr.io/pterodactyl/yolks:java_17', 'mod_loader' => 'forge']),
            'Huge' => $add($game, 8, 'Huge', ['min_memory_mb' => 32768]),
            'Old' => $add($game, 9, 'Old', ['active' => 0]),
            'Rust' => $add($rust, 12, 'Rust', ['is_default' => 1]),
        ];
        $this->owner = $this->createUser();
        $services = $container->get(ServiceRepository::class);
        $this->service = $services->create([
            'user_id' => $this->owner->id, 'integration_id' => $integration, 'category' => 'minecraft', 'name' => 'Survival', 'status' => 'active', 'billing_cycle' => 'monthly',
            'recurring_amount' => 899, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'next_due_at' => '2026-12-30 00:00:00',
            'config' => ['location_id' => 1, 'memory_mb' => 8192, 'disk_mb' => 20480, 'cpu_percent' => 200, 'backups' => 2, 'environment' => '{"SERVER_JARFILE": "custom.jar", "UNKNOWN_VAR": "x"}'],
            'game_id' => $game, 'game_name' => 'Minecraft', 'game_variant_id' => $this->variants['Paper'], 'game_variant_name' => 'Paper',
        ]);
        $services->mergeRemote($this->service, ['server_id' => 900, 'identifier' => '1a7ce997']);
    }

    private function changeTo(string $variant, bool $confirm = true, string $prefix = ''): \Nebrix\Http\Response
    {
        return $this->post($prefix . '/services/' . $this->service . '/software', ['variant' => (string) $this->variants[$variant]] + ($confirm ? ['confirm' => '1'] : []));
    }

    private function changes(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_software_changes');
    }

    private function runJob(): void
    {
        $payload = json_decode((string) $this->db->fetchValue("SELECT payload FROM nx_jobs WHERE type = 'game.software_change' ORDER BY id DESC LIMIT 1"), true);
        $this->app->container()->get(SoftwareChangeJob::class)->handle(is_array($payload) ? $payload : []);
    }

    /**
     * @return array<string, int>
     */
    public static function panelVersions(): array
    {
        return ['Pterodactyl 1.x' => [1], 'Pterodactyl 2.x' => [2]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('panelVersions')]
    public function testOwnerChangesTheSoftwareAndTheServerIsReinstalled(int $version): void
    {
        $this->setUpServer($version);
        $this->actingAs($this->owner);

        $page = $this->get('/services/' . $this->service . '/software');
        self::assertSame(200, $page->status());
        foreach (['The server will be reinstalled.', 'value="' . $this->variants['Vanilla'] . '"', 'value="' . $this->variants['Forge'] . '"', 'Create a backup now', 'name="confirm"'] as $text) {
            self::assertStringContainsString($text, $page->body());
        }
        foreach (['value="' . $this->variants['Paper'] . '"', 'value="' . $this->variants['Huge'] . '"', 'value="' . $this->variants['Old'] . '"', 'value="' . $this->variants['Rust'] . '"'] as $text) {
            self::assertStringNotContainsString($text, $page->body(), 'Not the current one, not too large, no inactive ones, none of another game.');
        }
        self::assertStringContainsString('/services/' . $this->service . '/software', $this->get('/services/' . $this->service)->body(), 'The service page links the change.');

        // Without the confirmation nothing happens.
        $this->changeTo('Forge', false);
        self::assertSame(0, $this->changes());

        $this->assertRedirect($this->changeTo('Forge'), '/services/' . $this->service);
        $change = $this->db->fetchOne('SELECT * FROM nx_game_software_changes') ?? [];
        self::assertSame(['queued', 'Paper', 'Forge', 0], [$change['status'], $change['from_name'], $change['to_name'], (int) $change['by_staff']]);
        self::assertSame('running', $this->db->fetchValue("SELECT status FROM nx_service_tasks WHERE service_id = ? AND kind = 'software_change'", [$this->service]));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.software_change_requested' AND target_id = ?", [$this->service]));
        // The live status shows the task.
        $tasks = $this->app->container()->get(LiveStatus::class)->forService($this->service)['tasks'] ?? [];
        self::assertSame('software_change', $tasks[0]['kind'] ?? null);
        self::assertSame([], $this->http->requests('PATCH', '/api/application/servers/900/startup'), 'Nothing is changed before the job runs.');

        $this->runJob();
        $patch = $this->http->requests('PATCH', '/api/application/servers/900/startup');
        self::assertCount(1, $patch);
        self::assertSame([
            'egg' => 7,
            'startup' => 'java -jar {{SERVER_JARFILE}}',
            'image' => 'ghcr.io/pterodactyl/yolks:java_17',
            // Egg defaults + product values for variables the egg has (the game's values belong to the game's egg).
            'environment' => ['MC_VERSION' => 'latest', 'SERVER_JARFILE' => 'custom.jar'],
            'skip_scripts' => false,
        ], FakeHttp::json($patch[0]));
        self::assertCount(1, $this->http->requests('GET', $version === 1 ? '/api/application/nests/1/eggs/7' : '/api/application/eggs/7'));
        self::assertCount(1, $this->http->requests('POST', '/api/application/servers/900/reinstall'));
        $paths = array_map(static fn (array $e): string => $e['request']->getMethod() . ' ' . $e['request']->getUri()->getPath(), $this->http->history);
        self::assertLessThan(array_search('POST /api/application/servers/900/reinstall', $paths, true), array_search('PATCH /api/application/servers/900/startup', $paths, true), 'Egg first, then the reinstall.');

        $service = $this->app->container()->get(ServiceRepository::class)->find($this->service);
        self::assertSame([$this->variants['Forge'], 'Forge'], [(int) $service?->attributes['game_variant_id'], $service?->attributes['game_variant_name']]);
        self::assertSame('reinstalling', $this->db->fetchValue('SELECT status FROM nx_game_software_changes'));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.software_changed'"));
        // The mod installer follows the new software.
        self::assertSame(['forge', 'mods'], array_values(array_intersect_key($this->app->container()->get(ModInstaller::class)->settingsFor($service ?? throw new \RuntimeException()) ?? [], ['loader' => 1, 'directory' => 1])));

        // Running the job again changes nothing (idempotent).
        $this->runJob();
        self::assertCount(1, $this->http->requests('POST', '/api/application/servers/900/reinstall'));

        // The scheduler follows the reinstall until Pterodactyl reports the server ready.
        $tracked = $this->app->container()->get(TrackedTasks::class);
        self::assertSame(0, $tracked->poll());
        $this->panel->serverStatus = null;
        self::assertSame(1, $tracked->poll());
        self::assertSame('done', $this->db->fetchValue('SELECT status FROM nx_game_software_changes'));
        self::assertSame('done', $this->db->fetchValue("SELECT status FROM nx_service_tasks WHERE kind = 'software_change'"));
        self::assertSame([], $this->app->container()->get(LiveStatus::class)->forService($this->service)['tasks'] ?? []);
    }

    public function testRefusedWhileTasksRunAndForInvalidChoices(): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);

        // A backup is running.
        $this->db->insert('nx_service_tasks', ['service_id' => $this->service, 'kind' => 'backup_create', 'status' => 'running', 'created_at' => '2026-11-30 11:59:00', 'updated_at' => '2026-11-30 11:59:00']);
        self::assertStringContainsString('Another task of this server is still running.', $this->get('/services/' . $this->service . '/software')->body());
        $this->changeTo('Forge');
        self::assertSame(0, $this->changes());
        $this->db->run("UPDATE nx_service_tasks SET status = 'done'");

        // Invalid choices: the current one, too large, inactive, another game, unknown.
        foreach (['Paper', 'Huge', 'Old', 'Rust'] as $variant) {
            $this->changeTo($variant);
            self::assertSame(0, $this->changes(), $variant);
        }
        $this->post('/services/' . $this->service . '/software', ['variant' => '999999', 'confirm' => '1']);
        self::assertSame(0, $this->changes());

        // One change at a time.
        $this->changeTo('Forge');
        $this->changeTo('Vanilla');
        self::assertSame(1, $this->changes());

        // Not while the server is suspended.
        $this->db->run("UPDATE nx_game_software_changes SET status = 'done'");
        $this->db->run("UPDATE nx_service_tasks SET status = 'done'");
        $this->db->run("UPDATE nx_services SET status = 'suspended' WHERE id = ?", [$this->service]);
        self::assertSame(404, $this->get('/services/' . $this->service . '/software')->status());
        self::assertSame(404, $this->changeTo('Vanilla')->status());
    }

    public function testTheJobChecksTheVariantAgainBeforeTouchingThePanel(): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);
        $other = $this->app->container()->get(IntegrationRepository::class)->create('pterodactyl', 'Other', true, ['base_url' => 'https://203.0.113.21', 'verify_tls' => true], ['application_api_key' => 'ptla_' . str_repeat('c', 40)]);
        foreach ([
            'deactivated' => 'UPDATE nx_game_variants SET active = 0 WHERE id = ?',
            'egg gone from the panel' => 'UPDATE nx_game_variants SET available = 0 WHERE id = ?',
            'needs more memory than the server has' => 'UPDATE nx_game_variants SET min_memory_mb = 16384 WHERE id = ?',
            'moved to another panel' => 'UPDATE nx_game_variants SET integration_id = ' . $other . ' WHERE id = ?',
        ] as $case => $sql) {
            $this->db->run('UPDATE nx_game_variants SET active = 1, available = 1, min_memory_mb = 8192, integration_id = (SELECT integration_id FROM nx_services WHERE id = ?) WHERE id = ?', [$this->service, $this->variants['Forge']]);
            $this->db->run("UPDATE nx_game_software_changes SET status = 'failed'");
            $this->db->run("UPDATE nx_service_tasks SET status = 'failed'");
            $this->app->container()->get(\Nebrix\Security\RateLimiter::class)->clear('service-reinstall:' . $this->service);
            $this->changeTo('Forge');
            self::assertSame('queued', $this->db->fetchValue('SELECT status FROM nx_game_software_changes ORDER BY id DESC LIMIT 1'), $case);
            $this->db->run($sql, [$this->variants['Forge']]);
            try {
                $this->runJob();
                self::fail($case);
            } catch (\Nebrix\Queue\PermanentJobFailure) {
            }
            self::assertSame([], $this->http->requests('PATCH', '/api/application/servers/900/startup'), $case);
            self::assertSame('Paper', $this->db->fetchValue('SELECT game_variant_name FROM nx_services WHERE id = ?', [$this->service]), $case);
        }
    }

    public function testAFailedReinstallKeepsTheAppliedSoftwareAndCanBeRepaired(): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);
        $this->changeTo('Forge');
        $this->panel->failReinstall = 500;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $this->runJob();
                self::fail('The reinstall fails.');
            } catch (IntegrationException) {
            }
        }
        // The new egg was applied once; the retries only repeated the reinstall.
        self::assertCount(1, $this->http->requests('PATCH', '/api/application/servers/900/startup'));
        self::assertCount(3, $this->http->requests('POST', '/api/application/servers/900/reinstall'));
        self::assertSame('egg_applied', $this->db->fetchValue('SELECT status FROM nx_game_software_changes'));
        $payload = json_decode((string) $this->db->fetchValue("SELECT payload FROM nx_jobs WHERE type = 'game.software_change'"), true);
        $this->app->container()->get(SoftwareChangeJob::class)->failed(is_array($payload) ? $payload : [], 'HTTP 500');

        // The service records what the server really has: Forge (egg, startup, image) – and the mod installer follows it.
        $service = $this->app->container()->get(ServiceRepository::class)->find($this->service) ?? throw new \RuntimeException('missing');
        self::assertSame('Forge', $service->attributes['game_variant_name']);
        self::assertSame('forge', $this->app->container()->get(ModInstaller::class)->settingsFor($service)['loader'] ?? null);
        self::assertSame('failed', $this->db->fetchValue('SELECT status FROM nx_game_software_changes'));
        $audit = json_decode((string) $this->db->fetchValue("SELECT details FROM nx_audit_log WHERE action = 'service.software_change_failed' AND target_id = ?", [$this->service]), true);
        self::assertSame([true, 'Forge'], [$audit['egg_applied'] ?? null, $audit['to'] ?? null]);

        // Repair: Forge is offered again and reinstalls the server.
        $software = $this->app->container()->get(SoftwareChangeService::class);
        self::assertTrue($software->needsRepair($service));
        self::assertContains($this->variants['Forge'], array_map(static fn (array $v): int => (int) $v['id'], $software->choices($service)));
        $page = $this->get('/services/' . $this->service . '/software')->body();
        self::assertStringContainsString('The last change of the server software did not finish', $page);
        self::assertStringContainsString('current – reinstall to repair', $page);
        $this->panel->failReinstall = 0;
        $this->app->container()->get(\Nebrix\Security\RateLimiter::class)->clear('service-reinstall:' . $this->service);
        $this->assertRedirect($this->changeTo('Forge'), '/services/' . $this->service);
        $this->runJob();
        self::assertSame('reinstalling', $this->db->fetchValue('SELECT status FROM nx_game_software_changes ORDER BY id DESC LIMIT 1'));
        self::assertCount(4, $this->http->requests('POST', '/api/application/servers/900/reinstall'));
        self::assertFalse($software->needsRepair($this->app->container()->get(ServiceRepository::class)->find($this->service) ?? throw new \RuntimeException('missing')));
    }

    /**
     * @return array<string, array{string|null, string}>
     */
    public static function panelStatuses(): array
    {
        return [
            'ready' => [null, 'done'],
            'install failed' => ['install_failed', 'failed'],
            'reinstall failed' => ['reinstall_failed', 'failed'],
            'still installing' => ['installing', 'reinstalling'],
            'restoring a backup' => ['restoring_backup', 'reinstalling'],
            'suspended (says nothing about the reinstall)' => ['suspended', 'reinstalling'],
            'unknown state of a newer panel' => ['migrating', 'reinstalling'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('panelStatuses')]
    public function testTheReinstallFollowsEveryServerStatusOfThePanel(?string $status, string $expected): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);
        $this->changeTo('Forge');
        $this->runJob();
        $this->panel->serverStatus = $status;
        $this->app->container()->get(TrackedTasks::class)->poll();
        self::assertSame($expected, $this->db->fetchValue('SELECT status FROM nx_game_software_changes'));
        self::assertSame($expected === 'reinstalling' ? 'running' : $expected, $this->db->fetchValue("SELECT status FROM nx_service_tasks WHERE kind = 'software_change'"));
        if ($expected === 'failed') {
            // A failed reinstall is repaired by choosing the software again.
            self::assertTrue($this->app->container()->get(SoftwareChangeService::class)->needsRepair($this->app->container()->get(ServiceRepository::class)->find($this->service) ?? throw new \RuntimeException('missing')));
        }
        self::assertSame($expected === 'done' ? true : ($expected === 'failed' ? false : null), \Nebrix\Integration\Pterodactyl\PterodactylClient::taskOutcome($status));
    }

    public function testDestructiveActionsWaitWhileTheSoftwareChanges(): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);
        $runner = $this->app->container()->get(\Nebrix\Provisioning\ServiceActionRunner::class);
        $service = fn (): \Nebrix\Service\Service => $this->app->container()->get(ServiceRepository::class)->find($this->service) ?? throw new \RuntimeException('missing');
        $this->changeTo('Forge');

        foreach (['backup_restore' => ['backup' => FakePterodactyl::BACKUP], 'backup_create' => [], 'backup_delete' => ['backup' => FakePterodactyl::BACKUP]] as $action => $input) {
            try {
                $runner->run($service(), $action, $input, $this->owner->id, null);
                self::fail($action . ' must wait');
            } catch (\Nebrix\Provisioning\ServiceStateException $exception) {
                self::assertSame('The server software is being changed. Please wait until it has finished.', $exception->getMessage());
            }
        }
        self::assertSame([], $this->http->requests('POST', '/api/client/servers/1a7ce997/backups.*'));
        // Through the service page as well.
        $this->post('/services/' . $this->service . '/action', ['action' => 'backup_restore', 'backup' => FakePterodactyl::BACKUP]);
        self::assertSame([], $this->http->requests('POST', '/api/client/servers/1a7ce997/backups/.*/restore'));
        // The mod installer neither installs nor removes files.
        try {
            $this->app->container()->get(ModInstaller::class)->install($service(), 'AbCd1234', $this->owner->id, null);
            self::fail('No installation during the change.');
        } catch (\Nebrix\Provisioning\ServiceStateException $exception) {
            self::assertSame('The server software is being changed. Please wait until it has finished.', $exception->getMessage());
        }
        // Power signals stay allowed.
        $runner->run($service(), 'restart', [], $this->owner->id, null);
        self::assertCount(1, $this->http->requests('POST', '/api/client/servers/1a7ce997/power'));

        // Afterwards everything works again.
        $this->runJob();
        $this->panel->serverStatus = null;
        $this->app->container()->get(TrackedTasks::class)->poll();
        $runner->run($service(), 'backup_restore', ['backup' => FakePterodactyl::BACKUP], $this->owner->id, null);
        self::assertCount(1, $this->http->requests('POST', '/api/client/servers/1a7ce997/backups/.*/restore'));
    }

    public function testChangesShareTheReinstallBudgetAndOnlyQueuedOnesCount(): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);
        $limiter = $this->app->container()->get(\Nebrix\Security\RateLimiter::class);
        $finish = function (): void {
            $this->db->run("UPDATE nx_game_software_changes SET status = 'done'");
            $this->db->run("UPDATE nx_service_tasks SET status = 'done'");
        };

        // Refused requests (unknown software, missing confirmation) do not use the budget.
        for ($i = 0; $i < 5; $i++) {
            $this->post('/services/' . $this->service . '/software', ['variant' => '999999', 'confirm' => '1']);
            $this->changeTo('Forge', false);
        }
        self::assertSame(0, $limiter->attempts('service-reinstall:' . $this->service));

        foreach (['Forge', 'Vanilla', 'Forge'] as $variant) {
            $this->assertRedirect($this->changeTo($variant), '/services/' . $this->service);
            $finish();
        }
        self::assertSame(3, $limiter->attempts('service-reinstall:' . $this->service), 'The budget of the reinstall action (3 per hour).');
        self::assertSame(429, $this->changeTo('Vanilla')->status());
        self::assertSame(3, $this->changes());

        // A reinstall through the service page uses the same budget.
        $limiter->clear('service-reinstall:' . $this->service);
        for ($i = 0; $i < 3; $i++) {
            $limiter->hit('service-reinstall:' . $this->service, 3600);
        }
        self::assertSame(429, $this->changeTo('Vanilla')->status());
    }

    public function testSharedEditableVariablesAreKeptAndSoftwareSpecificOnesReset(): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);
        $this->panel->egg(7, 'Forge Minecraft', ['Java 17' => 'ghcr.io/pterodactyl/yolks:java_17'], [
            'MC_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar', 'FORGE_BUILD' => 'recommended', 'RCON_PASSWORD' => '', 'MAX_PLAYERS' => '20', 'ADMIN_TOKEN' => 'default',
        ]);
        $this->panel->locked = ['ADMIN_TOKEN'];
        // What the customer set on the Paper server.
        $this->panel->environment = [
            'MINECRAFT_VERSION' => '1.20.4', 'SERVER_JARFILE' => 'paper.jar', 'FORGE_BUILD' => 'custom', 'RCON_PASSWORD' => 's3cret-rcon', 'MAX_PLAYERS' => '50', 'ADMIN_TOKEN' => 'old', 'OTHER' => 'x',
        ];
        $this->changeTo('Forge');
        $this->runJob();

        $patch = FakeHttp::json($this->http->requests('PATCH', '/api/application/servers/900/startup')[0]);
        self::assertSame([
            'MC_VERSION' => 'latest',          // software-specific: default of the new software
            'SERVER_JARFILE' => 'custom.jar',  // the product's value wins (never carried over)
            'FORGE_BUILD' => 'recommended',    // software-specific (build)
            'RCON_PASSWORD' => 's3cret-rcon',  // kept: same name, editable
            'MAX_PLAYERS' => '50',             // kept
            'ADMIN_TOKEN' => 'default',        // not editable in the new egg: default
        ], $patch['environment']);
        $audit = (string) $this->db->fetchValue("SELECT details FROM nx_audit_log WHERE action = 'service.software_changed'");
        self::assertSame(['RCON_PASSWORD', 'MAX_PLAYERS'], json_decode($audit, true)['kept_variables'] ?? null);
        self::assertStringNotContainsString('s3cret-rcon', $audit, 'Values are never logged.');
        self::assertStringContainsString('Startup variables that both versions share', $this->get('/services/' . $this->service . '/software')->body());
    }

    public function testAnExpiredChangeIsNeverRevivedByALateJob(): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);
        $this->changeTo('Forge');
        // The scheduler gives up after 6 hours (the job never ran, e.g. the worker was down).
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 18:30:00'));
        $this->app->container()->get(TrackedTasks::class)->poll();
        self::assertSame('failed', $this->db->fetchValue('SELECT status FROM nx_game_software_changes'));

        $this->runJob();
        self::assertSame('failed', $this->db->fetchValue('SELECT status FROM nx_game_software_changes'), 'Not overwritten.');
        self::assertSame([], $this->http->requests('PATCH', '/api/application/servers/900/startup'), 'Nothing is sent to the panel.');
        self::assertNull($this->app->container()->get(SoftwareChangeService::class)->blocker($this->app->container()->get(ServiceRepository::class)->find($this->service) ?? throw new \RuntimeException('missing')), 'A new change can start.');
    }

    public function testFailuresEndTheChangeWithoutTouchingTheService(): void
    {
        $this->setUpServer();
        $this->actingAs($this->owner);
        $this->changeTo('Forge');
        $this->panel->failStartup = 422;
        try {
            $this->runJob();
            self::fail('The job fails while Pterodactyl refuses.');
        } catch (IntegrationException) {
        }
        self::assertSame([], $this->http->requests('POST', '/api/application/servers/900/reinstall'), 'No reinstall without the new egg.');
        $payload = json_decode((string) $this->db->fetchValue("SELECT payload FROM nx_jobs WHERE type = 'game.software_change'"), true);
        $this->app->container()->get(SoftwareChangeJob::class)->failed(is_array($payload) ? $payload : [], 'HTTP 422');
        self::assertSame(['failed', 'HTTP 422'], array_values($this->db->fetchOne('SELECT status, error FROM nx_game_software_changes') ?? []));
        self::assertSame('failed', $this->db->fetchValue("SELECT status FROM nx_service_tasks WHERE kind = 'software_change'"));
        self::assertSame('Paper', $this->db->fetchValue('SELECT game_variant_name FROM nx_services WHERE id = ?', [$this->service]));
        $page = $this->get('/services/' . $this->service . '/software')->body();
        self::assertStringContainsString('The change did not succeed. Our team has been notified.', $page);
        self::assertStringNotContainsString('HTTP 422', $page, 'Details are for staff only.');
    }

    public function testTeamMembersAndCustomerGroupsFollowTheManagePermission(): void
    {
        $this->setUpServer();
        $member = $this->createUser();
        $this->db->insert('nx_account_members', [
            'owner_id' => $this->owner->id, 'member_id' => $member->id, 'email' => $member->email, 'permissions' => 'services.view',
            'all_services' => 1, 'status' => 'active', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
        $this->actingAs($member);
        self::assertSame(404, $this->get('/services/' . $this->service . '/software')->status());
        self::assertSame(404, $this->changeTo('Forge')->status());
        self::assertStringNotContainsString('/software', $this->get('/services/' . $this->service)->body());

        $this->db->run("UPDATE nx_account_members SET permissions = 'services.view,services.manage' WHERE member_id = ?", [$member->id]);
        self::assertSame(200, $this->get('/services/' . $this->service . '/software')->status());

        // The owner's customer group may not manage services: nobody of the team may.
        $group = $this->db->insert('nx_customer_groups', ['name' => 'Locked', 'discount_bp' => 0, 'can_order' => 1, 'can_manage_services' => 0, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00']);
        $this->db->run('UPDATE nx_users SET customer_group_id = ? WHERE id = ?', [$group, $this->owner->id]);
        self::assertSame(404, $this->get('/services/' . $this->service . '/software')->status());
        $this->actingAs($this->owner);
        self::assertSame(404, $this->changeTo('Forge')->status());

        // Other customers never see it.
        $this->db->run('UPDATE nx_users SET customer_group_id = NULL WHERE id = ?', [$this->owner->id]);
        $this->actingAs($this->createUser());
        self::assertSame(404, $this->get('/services/' . $this->service . '/software')->status());
        self::assertSame(404, $this->changeTo('Forge')->status());
        self::assertSame(0, $this->changes());
    }

    public function testStaffChangeTheSoftwareFromTheAdminServicePage(): void
    {
        $this->setUpServer();
        $this->actingAs($this->staffWith(['services.view']));
        self::assertSame(403, $this->get('/admin/services/' . $this->service . '/software')->status());
        self::assertSame(403, $this->changeTo('Vanilla', true, '/admin')->status());

        $staff = $this->staffWith(['services.view', 'services.manage']);
        $this->actingAs($staff);
        self::assertStringContainsString('/admin/services/' . $this->service . '/software', $this->get('/admin/services/' . $this->service)->body());
        self::assertSame(200, $this->get('/admin/services/' . $this->service . '/software')->status());
        $this->assertRedirect($this->changeTo('Vanilla', true, '/admin'), '/admin/services/' . $this->service);
        self::assertSame([1, $staff->id], array_map('intval', array_values($this->db->fetchOne('SELECT by_staff, requested_by FROM nx_game_software_changes') ?? [])));

        $this->runJob();
        // Vanilla uses the game's egg: the game's values apply, the product's win; unknown variables are dropped.
        $patch = FakeHttp::json($this->http->requests('PATCH', '/api/application/servers/900/startup')[0]);
        self::assertSame([5, 'ghcr.io/pterodactyl/yolks:java_21', ['VANILLA_VERSION' => '1.21.1', 'SERVER_JARFILE' => 'custom.jar']], [$patch['egg'], $patch['image'], $patch['environment']]);
        self::assertNull($this->app->container()->get(ModInstaller::class)->settingsFor($this->app->container()->get(ServiceRepository::class)->find($this->service) ?? throw new \RuntimeException()), 'Vanilla has no mod loader.');
        self::assertTrue((json_decode((string) $this->db->fetchValue("SELECT details FROM nx_audit_log WHERE action = 'service.software_change_requested'"), true)['staff'] ?? null) === true);
        self::assertTrue($this->app->container()->get(SoftwareChangeService::class)->running($this->app->container()->get(ServiceRepository::class)->find($this->service) ?? throw new \RuntimeException()));
    }
}
