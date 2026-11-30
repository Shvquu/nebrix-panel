<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use GuzzleHttp\ClientInterface;
use Nebrix\Auth\Role;
use Nebrix\Core\Config;
use Nebrix\Game\GameRepository;
use Nebrix\Game\GameVariantRepository;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Security\UrlGuard;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakePterodactyl;
use Nebrix\Tests\Support\MarketingTestHelpers;

/**
 * Server software of a game loaded from Pterodactyl (fake panels 1.x and
 * 2.x, tested against a mock only): loading the eggs, choosing variants,
 * Docker image and mod loader, default, sync with renamed and removed
 * eggs, errors, permissions and audit.
 */
final class GameVariantTest extends FeatureTestCase
{
    use MarketingTestHelpers;

    private FakeHttp $http;

    private FakePterodactyl $panel;

    private int $integration;

    private int $game;

    private function setUpPanel(int $version): void
    {
        $this->http = new FakeHttp();
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $this->panel = (new FakePterodactyl($this->http, $version))
            ->egg(5, 'Vanilla Minecraft', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21', 'Java 17' => 'ghcr.io/pterodactyl/yolks:java_17'], ['VANILLA_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar'])
            ->egg(6, 'Paper', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21'], ['MINECRAFT_VERSION' => 'latest', 'BUILD_NUMBER' => 'latest'])
            ->egg(7, 'Forge Minecraft', ['Java 17' => 'ghcr.io/pterodactyl/yolks:java_17'], ['MC_VERSION' => 'latest'])
            ->egg(12, 'Rust', ['Rust' => 'ghcr.io/parkervcp/games:rust'], ['MAX_PLAYERS' => '50'], 3);
        $this->integration = $container->get(IntegrationRepository::class)->create('pterodactyl', 'Games panel', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true, 'api_version' => 'auto'], ['application_api_key' => 'ptla_' . str_repeat('a', 40)]);
        $this->game = $container->get(GameRepository::class)->save(null, ['slug' => 'minecraft', 'name' => 'Minecraft', 'is_active' => 1, 'sort_order' => 0, 'nest_id' => $version === 1 ? 1 : null, 'egg_id' => 5]);
    }

    /**
     * @param array<string, array<string, string>> $rows
     */
    private function save(array $rows, string $default = ''): \Nebrix\Http\Response
    {
        return $this->post('/admin/games/' . $this->game . '/variants', ['rows' => $rows, 'default' => $default]);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function row(int $nest = 1, array $overrides = []): array
    {
        return $overrides + ['offered' => '1', 'name' => '', 'description' => '', 'sort' => '0', 'min_memory_gb' => '', 'docker_image' => '', 'mod_loader' => '', 'nest' => $nest > 0 ? (string) $nest : ''];
    }

    public function testPterodactylOneListsNestsAndEggsAndSavesTheChosenVariants(): void
    {
        $this->setUpPanel(1);
        $this->actingAs($this->createUser(Role::ADMIN));

        // Without a nest the page asks for one (1.x).
        $page = $this->get('/admin/games/' . $this->game, ['software' => 'load', 'software_integration' => (string) $this->integration])->body();
        self::assertStringContainsString('name="software_nest"', $page);
        self::assertStringContainsString('Nest 3', $page);
        self::assertStringNotContainsString('Vanilla Minecraft', $page);

        $page = $this->get('/admin/games/' . $this->game, ['software' => 'load', 'software_integration' => (string) $this->integration, 'software_nest' => '1'])->body();
        foreach (['Vanilla Minecraft', 'Paper', 'Forge Minecraft', 'ghcr.io/pterodactyl/yolks:java_17'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringNotContainsString('>Rust<', $page, 'Only the eggs of the chosen nest.');
        $listings = count($this->http->requests('GET', '/api/application/nests/1/eggs'));
        self::assertSame(1, $listings);

        $key = static fn (int $egg): string => '%d-' . $egg;
        $response = $this->save([
            sprintf($key(5), $this->integration) => $this->row(1, ['name' => 'Vanilla', 'description' => 'The original.', 'sort' => '1', 'docker_image' => 'ghcr.io/pterodactyl/yolks:java_17']),
            sprintf($key(6), $this->integration) => $this->row(1, ['sort' => '2', 'min_memory_gb' => '4', 'mod_loader' => 'paper']),
            sprintf($key(7), $this->integration) => $this->row(1, ['offered' => '', 'name' => 'Forge']),
        ], sprintf($key(6), $this->integration));
        $this->assertRedirect($response, '/admin/games/' . $this->game . '#software');
        // The listing of the panel is cached: saving did not ask again.
        self::assertCount($listings, $this->http->requests('GET', '/api/application/nests/1/eggs'));

        $variants = $this->app->container()->get(GameVariantRepository::class)->forGame($this->game);
        self::assertCount(2, $variants, 'Unticked new eggs are not stored.');
        $paper = $this->app->container()->get(GameVariantRepository::class)->findByEgg($this->game, $this->integration, 6) ?? [];
        self::assertSame(['Paper', 1, 6, 4096, 'paper', 1, 1], [$paper['name'], (int) $paper['nest_id'], (int) $paper['egg_id'], (int) $paper['min_memory_mb'], $paper['mod_loader'], (int) $paper['is_default'], (int) $paper['active']]);
        $vanilla = $this->app->container()->get(GameVariantRepository::class)->findByEgg($this->game, $this->integration, 5) ?? [];
        self::assertSame(['Vanilla', 'The original.', 'ghcr.io/pterodactyl/yolks:java_17', 0, null], [$vanilla['name'], $vanilla['description'], $vanilla['docker_image'], (int) $vanilla['is_default'], $vanilla['mod_loader']]);
        self::assertSame(['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21', 'Java 17' => 'ghcr.io/pterodactyl/yolks:java_17'], $vanilla['egg_images'], 'Egg data comes from the panel.');
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.variants_saved' AND target_id = ?", [$this->game]));

        // The page lists the stored variants without loading again.
        $page = $this->get('/admin/games/' . $this->game)->body();
        self::assertStringContainsString('value="Vanilla"', $page);
        self::assertStringContainsString('2 variants', $page);

        // Unticking deactivates (never deletes); the default moves to an active variant.
        $this->save([
            sprintf($key(5), $this->integration) => $this->row(1, ['name' => 'Vanilla']),
            sprintf($key(6), $this->integration) => $this->row(1, ['offered' => '']),
        ], sprintf($key(6), $this->integration));
        $rows = $this->db->fetchAll('SELECT egg_id, active, is_default FROM nx_game_variants WHERE game_id = ? ORDER BY egg_id', [$this->game]);
        self::assertSame([['egg_id' => 5, 'active' => 1, 'is_default' => 1], ['egg_id' => 6, 'active' => 0, 'is_default' => 0]], array_map(static fn (array $r): array => array_map('intval', $r), $rows));
    }

    public function testPterodactylTwoSearchesEggsWithoutNests(): void
    {
        $this->setUpPanel(2);
        $this->actingAs($this->createUser(Role::ADMIN));

        $page = $this->get('/admin/games/' . $this->game, ['software' => 'load', 'software_integration' => (string) $this->integration, 'software_search' => 'minecraft'])->body();
        self::assertStringNotContainsString('name="software_nest"', $page);
        self::assertStringContainsString('Vanilla Minecraft', $page);
        self::assertStringContainsString('Forge Minecraft', $page);
        self::assertStringNotContainsString('Rust server', $page, 'The search filters the eggs.');
        self::assertSame([], $this->http->requests('GET', '/api/application/nests.*'));

        $this->save([$this->integration . '-12' => $this->row(0)]);
        $rust = $this->app->container()->get(GameVariantRepository::class)->findByEgg($this->game, $this->integration, 12) ?? [];
        self::assertSame(['Rust', null, 1], [$rust['name'], $rust['nest_id'], (int) $rust['is_default']], 'The only variant is the default.');
    }

    public function testTamperedRowsAreRejected(): void
    {
        $this->setUpPanel(2);
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->get('/admin/games/' . $this->game, ['software' => 'load', 'software_integration' => (string) $this->integration]);

        // An image the egg does not have, an egg that does not exist, an unknown loader, a disabled integration.
        $this->save([$this->integration . '-5' => $this->row(0, ['docker_image' => 'evil.example/miner:latest'])]);
        $this->save([$this->integration . '-999' => $this->row(0)]);
        $this->save([$this->integration . '-6' => $this->row(0, ['mod_loader' => 'evil'])]);
        $other = $this->app->container()->get(IntegrationRepository::class)->create('pterodactyl', 'Disabled', false, ['base_url' => 'https://203.0.113.21'], ['application_api_key' => 'ptla_' . str_repeat('c', 40)]);
        $this->save([$other . '-5' => $this->row(0)]);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants'));

        // Rows of another game cannot be changed through this game.
        $otherGame = $this->app->container()->get(GameRepository::class)->save(null, ['slug' => 'rust', 'name' => 'Rust', 'is_active' => 1, 'sort_order' => 1]);
        $this->post('/admin/games/' . $otherGame . '/variants', ['rows' => [$this->integration . '-12' => $this->row(0)]]);
        $this->save([$this->integration . '-5' => $this->row(0, ['name' => 'Vanilla'])]);
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants WHERE game_id = ?', [$this->game]));
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants WHERE game_id = ?', [$otherGame]));
    }

    public function testARefusedRowChangesNothing(): void
    {
        $this->setUpPanel(2);
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->get('/admin/games/' . $this->game, ['software' => 'load', 'software_integration' => (string) $this->integration]);
        $this->save([$this->integration . '-5' => $this->row(0, ['name' => 'Vanilla']), $this->integration . '-6' => $this->row(0, ['name' => 'Paper'])], $this->integration . '-5');
        $audits = (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.variants_saved'");
        $before = $this->db->fetchAll('SELECT id, active, is_default, name FROM nx_game_variants ORDER BY id');

        // The first row would deactivate Vanilla (the default), the second has an image the egg does not have: nothing is written.
        $this->save([
            $this->integration . '-5' => $this->row(0, ['offered' => '']),
            $this->integration . '-6' => $this->row(0, ['name' => 'Renamed', 'docker_image' => 'evil.example/x:1']),
            $this->integration . '-7' => $this->row(0),
        ]);
        self::assertSame($before, $this->db->fetchAll('SELECT id, active, is_default, name FROM nx_game_variants ORDER BY id'));
        self::assertSame($audits, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.variants_saved'"));
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants WHERE game_id = ? AND is_default = 1 AND active = 1', [$this->game]));
    }

    public function testSyncRefreshesEggsAndMarksMissingOnesUnavailable(): void
    {
        $this->setUpPanel(1);
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->get('/admin/games/' . $this->game, ['software' => 'load', 'software_integration' => (string) $this->integration, 'software_nest' => '1']);
        $this->save([
            $this->integration . '-5' => $this->row(1, ['name' => 'Vanilla Minecraft', 'description' => 'Vanilla Minecraft server', 'docker_image' => 'ghcr.io/pterodactyl/yolks:java_17']),
            $this->integration . '-6' => $this->row(1, ['name' => 'Paper (fast)']),
            $this->integration . '-7' => $this->row(1),
        ], $this->integration . '-7');

        // In the panel: egg 5 renamed and its Java 17 image removed, egg 6 renamed, egg 7 deleted.
        $this->panel->egg(5, 'Minecraft Vanilla', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21'], [], 1, 'Mojang server');
        $this->panel->egg(6, 'PaperMC');
        unset($this->panel->eggs[7]);
        $this->assertRedirect($this->post('/admin/games/' . $this->game . '/variants/sync'), '/admin/games/' . $this->game . '#software');

        $repo = $this->app->container()->get(GameVariantRepository::class);
        $vanilla = $repo->findByEgg($this->game, $this->integration, 5) ?? [];
        self::assertSame(['Minecraft Vanilla', 'Mojang server', null, 'Minecraft Vanilla'], [$vanilla['name'], $vanilla['description'], $vanilla['docker_image'], $vanilla['egg_name']], 'Unchanged texts follow the panel; a removed image falls back to the egg default.');
        $paper = $repo->findByEgg($this->game, $this->integration, 6) ?? [];
        self::assertSame(['Paper (fast)', 'PaperMC'], [$paper['name'], $paper['egg_name']], 'A display name chosen by staff is kept.');
        $forge = $repo->findByEgg($this->game, $this->integration, 7) ?? [];
        self::assertSame([0, 1, 0], [(int) $forge['available'], (int) $forge['active'], (int) $forge['is_default']], 'A removed egg is marked unavailable, never deleted.');
        self::assertSame(3, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants'));
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants WHERE game_id = ? AND is_default = 1 AND available = 1', [$this->game]), 'Another variant became the default.');
        self::assertCount(2, $repo->active($this->game));
        self::assertStringContainsString('no longer in Pterodactyl', $this->get('/admin/games/' . $this->game)->body());
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.variants_synced'"));

        // The egg comes back: available again.
        $this->panel->egg(7, 'Forge Minecraft');
        $this->post('/admin/games/' . $this->game . '/variants/sync');
        self::assertSame(1, (int) ($repo->findByEgg($this->game, $this->integration, 7)['available'] ?? 0));
    }

    public function testPanelErrorsAreShownGenericallyAndLogged(): void
    {
        $this->setUpPanel(2);
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->panel->failEggs = 500;

        $page = $this->get('/admin/games/' . $this->game, ['software' => 'load', 'software_integration' => (string) $this->integration])->body();
        self::assertStringContainsString('Pterodactyl could not be reached or answered with an error. Details are in the log.', $page);
        self::assertStringNotContainsString('secret-detail', $page);

        // Sync with a failing panel changes nothing.
        $this->app->container()->get(GameVariantRepository::class)->save(null, ['game_id' => $this->game, 'integration_id' => $this->integration, 'egg_id' => 5, 'name' => 'Vanilla', 'egg_name' => 'Vanilla', 'active' => 1, 'available' => 1, 'is_default' => 1, 'sort' => 0]);
        $this->post('/admin/games/' . $this->game . '/variants/sync');
        self::assertSame(1, (int) $this->db->fetchValue('SELECT available FROM nx_game_variants WHERE egg_id = 5'));
    }

    public function testOnlyStaffWithProductManagementChangeTheSoftware(): void
    {
        $this->setUpPanel(2);
        $viewer = $this->staffWith(['products.view']);
        $this->actingAs($viewer);
        // Viewers see the section but cannot load from the panel or save.
        $page = $this->get('/admin/games/' . $this->game, ['software' => 'load', 'software_integration' => (string) $this->integration]);
        self::assertSame(200, $page->status());
        self::assertSame([], $this->http->history, 'Viewers never trigger requests to the panel.');
        self::assertSame(403, $this->save([$this->integration . '-5' => $this->row(0)])->status());
        self::assertSame(403, $this->post('/admin/games/' . $this->game . '/variants/sync')->status());

        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->save([$this->integration . '-5' => $this->row(0)])->status());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_variants'));
    }
}
