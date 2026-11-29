<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Core\Config;
use Nebrix\Game\GameRepository;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;

/**
 * Minecraft mod/plugin installer against fakes of the Modrinth API/CDN
 * and the Pterodactyl Client API: search filters, version choice, SHA-512
 * check, pull/upload transfer, removal, permissions.
 */
final class ModInstallerTest extends FeatureTestCase
{
    private const PROJECT = 'AbCd1234';
    private const JAR = "PK\x03\x04 fake plugin jar contents";

    private FakeHttp $http;

    private User $owner;

    private int $game;

    private int $service;

    /** @var list<array<string, mixed>> */
    private array $versions = [];

    private string $serverSide = 'required';

    /** @var list<array{path: string, body: string}> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:00'));
        $this->http = new FakeHttp();
        $container = $this->app->container();
        // No DNS in tests: Modrinth host names resolve to a documentation address (the fake answers).
        $container->set(UrlGuard::class, static fn (): UrlGuard => new UrlGuard(false, false, static fn (string $host): array => ['203.0.113.90']));
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));

        $sha = hash('sha512', self::JAR);
        $this->versions = [
            $this->version('Beta1111', '2.22.0-beta', 'beta', '2026-11-20T00:00:00Z', 'EssentialsX-2.22.0-beta.jar', $sha),
            $this->version('Rel11111', '2.21.0', 'release', '2026-10-01T00:00:00Z', 'EssentialsX-2.21.0.jar', $sha, [['project_id' => 'Vault123', 'dependency_type' => 'required']]),
            $this->version('Old11111', '2.20.0', 'release', '2026-01-01T00:00:00Z', 'EssentialsX-2.20.0.jar', $sha),
        ];
        $base = '/api/client/servers/1a7ce997';
        $this->http
            ->on('GET', '/v2/search', ['hits' => [
                ['project_id' => self::PROJECT, 'slug' => 'essentialsx', 'title' => 'EssentialsX <script>', 'description' => 'The essential plugin.', 'author' => 'Essentials', 'downloads' => 123456],
                ['project_id' => '../evil', 'slug' => 'evil', 'title' => 'Broken'],
            ], 'total_hits' => 2])
            ->on('GET', '/v2/project/(?<id>[A-Za-z0-9]{8})', fn ($r, array $m): Response => new Response(200, [], json_encode(['id' => $m['id'], 'slug' => 'essentialsx', 'title' => 'EssentialsX', 'server_side' => $this->serverSide], JSON_THROW_ON_ERROR)))
            ->on('GET', '/v2/project/(?<id>[A-Za-z0-9]{8})/version', fn (): Response => new Response(200, [], json_encode($this->versions, JSON_THROW_ON_ERROR)))
            ->on('GET', '/data/' . self::PROJECT . '/versions/(?<v>[A-Za-z0-9]{8})/(?<file>.+)', static fn (): Response => new Response(200, ['Content-Type' => 'application/java-archive'], self::JAR))
            ->on('GET', $base . '/startup', ['object' => 'list', 'data' => [
                ['object' => 'egg_variable', 'attributes' => ['env_variable' => 'SERVER_JARFILE', 'server_value' => 'server.jar']],
                ['object' => 'egg_variable', 'attributes' => ['env_variable' => 'MINECRAFT_VERSION', 'server_value' => '1.21.1']],
            ]])
            ->on('POST', $base . '/files/write', function ($request): Response {
                parse_str($request->getUri()->getQuery(), $query);
                $this->written[] = ['path' => (string) $query['file'], 'body' => (string) $request->getBody()];

                return new Response(204);
            })
            ->on('POST', $base . '/files/pull', [], 204)
            ->on('POST', $base . '/files/delete', [], 204);

        $integration = $container->get(IntegrationRepository::class)->create('pterodactyl', 'Games', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true], ['application_api_key' => 'ptla_' . str_repeat('a', 40), 'client_api_key' => 'ptlc_' . str_repeat('b', 40)]);
        $this->game = $container->get(GameRepository::class)->save(null, ['slug' => 'minecraft', 'name' => 'Minecraft', 'is_active' => 1, 'sort_order' => 0, 'mods_enabled' => 1, 'mod_loader' => 'paper']);
        $this->owner = $this->createUser();
        $services = $container->get(ServiceRepository::class);
        $this->service = $services->create([
            'user_id' => $this->owner->id, 'integration_id' => $integration, 'category' => 'minecraft', 'name' => 'Survival', 'status' => 'active',
            'billing_cycle' => 'monthly', 'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'next_due_at' => '2026-12-30 00:00:00', 'config' => [],
            'game_id' => $this->game, 'game_name' => 'Minecraft',
        ]);
        $services->mergeRemote($this->service, ['server_id' => 5, 'identifier' => '1a7ce997', 'allocation_ip' => '203.0.113.77', 'allocation_port' => 25565]);
    }

    /**
     * @param list<array<string, string>> $dependencies
     * @return array<string, mixed>
     */
    private function version(string $id, string $number, string $type, string $published, string $filename, string $sha512, array $dependencies = []): array
    {
        return [
            'id' => $id, 'project_id' => self::PROJECT, 'version_number' => $number, 'version_type' => $type, 'date_published' => $published,
            'loaders' => ['paper'], 'game_versions' => ['1.21.1'], 'dependencies' => $dependencies,
            'files' => [['url' => 'https://cdn.modrinth.com/data/' . self::PROJECT . '/versions/' . $id . '/' . rawurlencode($filename), 'filename' => $filename, 'primary' => true, 'size' => strlen(self::JAR), 'hashes' => ['sha512' => $sha512, 'sha1' => sha1(self::JAR)]]],
        ];
    }

    private function settings(): SettingsRepository
    {
        return $this->app->container()->get(SettingsRepository::class);
    }

    public function testSearchUsesTheServersLoaderAndVersion(): void
    {
        $this->actingAs($this->owner);
        self::assertStringContainsString('href="/services/' . $this->service . '/mods"', $this->get('/services/' . $this->service)->body());

        $page = $this->get('/services/' . $this->service . '/mods', ['q' => 'essentials']);
        self::assertSame(200, $page->status());
        self::assertStringContainsString('EssentialsX &lt;script&gt;', $page->body(), 'Texts from Modrinth are escaped.');
        self::assertStringContainsString('value="' . self::PROJECT . '"', $page->body());
        self::assertStringNotContainsString('../evil', $page->body(), 'Invalid project IDs are dropped.');
        self::assertStringContainsString('Paper (plugins) · Minecraft 1.21.1 · plugins/', $page->body());

        $search = $this->http->requests('GET', '/v2/search')[0];
        self::assertSame('api.modrinth.com', $search->getUri()->getHost());
        parse_str($search->getUri()->getQuery(), $query);
        self::assertSame([['categories:paper', 'categories:spigot', 'categories:bukkit'], ['server_side:required', 'server_side:optional'], ['versions:1.21.1']], json_decode((string) $query['facets'], true));
        self::assertSame('essentials', $query['query']);
        self::assertSame('NebrixPanel/2.0 (game server mod installer)', $search->getHeaderLine('User-Agent'));
        self::assertSame('', $search->getHeaderLine('Authorization'), 'No credentials are sent to Modrinth.');

        // Cached: the same search does not ask Modrinth again.
        $this->get('/services/' . $this->service . '/mods', ['q' => 'essentials']);
        self::assertCount(1, $this->http->requests('GET', '/v2/search'));
    }

    public function testInstallTransfersTheVerifiedReleaseThroughThePanel(): void
    {
        $this->actingAs($this->owner);
        $response = $this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT]);
        $this->assertRedirect($response, '/services/' . $this->service . '/mods');

        self::assertSame([['path' => '/plugins/EssentialsX-2.21.0.jar', 'body' => self::JAR]], $this->written, 'The newest release, not the beta.');
        self::assertSame('https://cdn.modrinth.com/data/' . self::PROJECT . '/versions/Rel11111/EssentialsX-2.21.0.jar', (string) $this->http->requests('GET', '/data/.+')[0]->getUri());
        parse_str($this->http->requests('GET', '/v2/project/' . self::PROJECT . '/version')[0]->getUri()->getQuery(), $query);
        self::assertSame(['["paper","spigot","bukkit"]', '["1.21.1"]'], [$query['loaders'], $query['game_versions']]);
        $row = $this->db->fetchOne('SELECT * FROM nx_service_mods WHERE service_id = ?', [$this->service]);
        self::assertSame(['EssentialsX', '2.21.0', 'plugins', 'EssentialsX-2.21.0.jar', 1, $this->owner->id], [$row['title'], $row['version_number'], $row['directory'], $row['filename'], (int) $row['verified'], (int) $row['installed_by']]);
        self::assertSame(hash('sha512', self::JAR), $row['sha512']);
        self::assertSame('{"project":"AbCd1234","version":"Rel11111","file":"plugins/EssentialsX-2.21.0.jar","verified":true}', $this->db->fetchValue("SELECT details FROM nx_audit_log WHERE action = 'service.mod_installed'"));

        $page = $this->followRedirect($response)->body();
        self::assertStringContainsString('The file has been installed.', $page);
        self::assertStringContainsString('This project needs further mods or plugins.', $page, 'Required dependencies are pointed out.');
        self::assertStringContainsString('SHA-512 verified', $page);
    }

    public function testAChecksumMismatchInstallsNothing(): void
    {
        $this->versions = [$this->version('Rel11111', '2.21.0', 'release', '2026-10-01T00:00:00Z', 'EssentialsX-2.21.0.jar', hash('sha512', 'something else'))];
        $this->actingAs($this->owner);
        $page = $this->followRedirect($this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT]))->body();
        self::assertStringContainsString('The file could not be installed.', $page);
        self::assertSame([], $this->written);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_service_mods'));

        // Files outside the Modrinth CDN or with unsafe names are never used.
        $this->versions = [array_replace($this->version('Rel11111', '2.21.0', 'release', '2026-10-01T00:00:00Z', 'EssentialsX.jar', hash('sha512', self::JAR)), ['files' => [
            ['url' => 'https://evil.example/x.jar', 'filename' => 'x.jar', 'primary' => true, 'size' => 1, 'hashes' => ['sha512' => hash('sha512', self::JAR)]],
            ['url' => 'https://cdn.modrinth.com/data/' . self::PROJECT . '/versions/Rel11111/..%2Fserver.jar', 'filename' => '../server.jar', 'primary' => false, 'size' => 1, 'hashes' => ['sha512' => hash('sha512', self::JAR)]],
        ]])];
        $page = $this->followRedirect($this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT]))->body();
        self::assertStringContainsString('There is no version of this project', $page);
        self::assertCount(0, $this->http->requests('GET', '/x.jar'));

        // Client-only mods are refused.
        $this->serverSide = 'unsupported';
        $page = $this->followRedirect($this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT]))->body();
        self::assertStringContainsString('only runs on clients', $page);
        self::assertSame(404, $this->post('/services/' . $this->service . '/mods/install', ['project' => '../../x'])->status());
    }

    public function testPullTransferAndFallbackToUpload(): void
    {
        $this->settings()->set('live.mods_transfer', 'pull');
        $this->actingAs($this->owner);
        $this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT]);
        $pull = json_decode((string) $this->http->requests('POST', '/api/client/servers/1a7ce997/files/pull')[0]->getBody(), true);
        self::assertSame(['url' => 'https://cdn.modrinth.com/data/' . self::PROJECT . '/versions/Rel11111/EssentialsX-2.21.0.jar', 'directory' => '/plugins', 'filename' => 'EssentialsX-2.21.0.jar', 'use_header' => false, 'foreground' => true], $pull);
        self::assertSame([], $this->written);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT verified FROM nx_service_mods'), 'Wings downloaded it: not verified by the panel.');

        // The node does not allow remote downloads: the panel transfers the file itself.
        $this->http->on('POST', '/api/client/servers/1a7ce997/files/pull', ['errors' => [['detail' => 'This node does not allow remote downloads.']]], 400);
        $this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT]);
        self::assertCount(1, $this->written);
        self::assertSame(1, (int) $this->db->fetchValue('SELECT verified FROM nx_service_mods'));
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_service_mods'), 'Reinstalling updates the record.');
    }

    public function testOnlyFilesInstalledThroughThePanelCanBeRemoved(): void
    {
        $this->actingAs($this->owner);
        $this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT]);
        $modId = (int) $this->db->fetchValue('SELECT id FROM nx_service_mods');

        // Another customer's server with an installed file.
        $other = $this->createUser();
        $foreign = $this->app->container()->get(ServiceRepository::class)->create([
            'user_id' => $other->id, 'integration_id' => (int) $this->db->fetchValue('SELECT integration_id FROM nx_services WHERE id = ?', [$this->service]), 'category' => 'minecraft', 'name' => 'Other', 'status' => 'active',
            'billing_cycle' => 'monthly', 'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'config' => [], 'game_id' => $this->game,
        ]);
        $this->db->run('UPDATE nx_service_mods SET service_id = ? WHERE id = ?', [$foreign, $modId]);
        $page = $this->followRedirect($this->post('/services/' . $this->service . '/mods/' . $modId . '/remove'))->body();
        self::assertStringContainsString('This file was not installed through the panel.', $page);
        self::assertCount(0, $this->http->requests('POST', '/api/client/servers/1a7ce997/files/delete'));

        $this->db->run('UPDATE nx_service_mods SET service_id = ? WHERE id = ?', [$this->service, $modId]);
        $this->post('/services/' . $this->service . '/mods/' . $modId . '/remove');
        self::assertSame(['root' => '/plugins', 'files' => ['EssentialsX-2.21.0.jar']], json_decode((string) $this->http->requests('POST', '/api/client/servers/1a7ce997/files/delete')[0]->getBody(), true));
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_service_mods'));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.mod_removed'"));
    }

    public function testOnlyManagersOfMinecraftServersGetTheInstaller(): void
    {
        $member = $this->createUser();
        $this->db->insert('nx_account_members', [
            'owner_id' => $this->owner->id, 'member_id' => $member->id, 'email' => $member->email, 'permissions' => 'services.view',
            'all_services' => 1, 'status' => 'active', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
        $this->actingAs($member);
        self::assertStringNotContainsString('/mods"', $this->get('/services/' . $this->service)->body());
        self::assertSame(404, $this->get('/services/' . $this->service . '/mods')->status());
        self::assertSame(404, $this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT])->status());

        $this->db->run("UPDATE nx_account_members SET permissions = 'services.view,services.manage' WHERE member_id = ?", [$member->id]);
        self::assertSame(200, $this->get('/services/' . $this->service . '/mods')->status());

        $this->actingAs($this->createUser());
        self::assertSame(404, $this->get('/services/' . $this->service . '/mods')->status());

        // Games without the installer.
        $this->actingAs($this->owner);
        $this->db->update('nx_games', ['mods_enabled' => 0], ['id' => $this->game]);
        self::assertSame(404, $this->get('/services/' . $this->service . '/mods')->status());
        self::assertSame([], $this->written);

        // Rate limit for installs per server.
        $this->db->update('nx_games', ['mods_enabled' => 1], ['id' => $this->game]);
        for ($i = 0; $i < 10; $i++) {
            $this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT]);
        }
        self::assertSame(429, $this->post('/services/' . $this->service . '/mods/install', ['project' => self::PROJECT])->status());
    }

    public function testGameFormStoresTheInstallerSettings(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->post('/admin/games', ['name' => 'Fabric', 'slug' => 'fabric-mc', 'is_active' => '1', 'mods_enabled' => '1', 'mod_loader' => 'fabric', 'mod_game_version' => '1.20.4']);
        self::assertSame(['1', 'fabric', '1.20.4'], array_map('strval', array_values($this->db->fetchOne("SELECT mods_enabled, mod_loader, mod_game_version FROM nx_games WHERE slug = 'fabric-mc'") ?? [])));

        $this->post('/admin/games', ['name' => 'No loader', 'slug' => 'no-loader', 'mods_enabled' => '1']);
        $this->post('/admin/games', ['name' => 'Bad version', 'slug' => 'bad-version', 'mod_loader' => 'paper', 'mod_game_version' => '1.21; rm -rf']);
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_games WHERE slug IN ('no-loader', 'bad-version')"));
    }
}
