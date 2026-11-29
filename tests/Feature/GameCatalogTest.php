<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Auth\Role;
use Nebrix\Billing\OrderService;
use Nebrix\Core\Config;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRepository;
use Nebrix\Payment\PaymentService;
use Nebrix\Provisioning\ProvisioningService;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\MarketingTestHelpers;

/**
 * Game catalog: administration (permissions, image upload, audit, delete
 * rules), the product form, the game picker and the pages of the games on
 * the website (filtering, sold out, promotions, SEO, sitemap), the store,
 * and the game kept with orders and services.
 */
final class GameCatalogTest extends FeatureTestCase
{
    use MarketingTestHelpers;

    private string $imageDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/nebrix-games-' . bin2hex(random_bytes(4));
        $dir = $this->imageDir;
        $this->app->container()->set(GameImageStore::class, static fn ($c): GameImageStore => new GameImageStore($c->get(Config::class), $dir, false));
    }

    protected function tearDown(): void
    {
        if ($this->imageDir !== '' && is_dir($this->imageDir)) {
            foreach (glob($this->imageDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->imageDir);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function game(string $name, string $slug, array $data = []): int
    {
        return $this->app->container()->get(GameRepository::class)->save(null, $data + [
            'name' => $name, 'slug' => $slug, 'short_description' => $name . ' with mods', 'is_active' => 1, 'sort_order' => 0, 'egg_id' => 5, 'nest_id' => 1,
        ]);
    }

    /**
     * A game server package (Pterodactyl config without an egg: the game has it).
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $extra
     */
    private function package(string $name, int $price, ?int $game, array $config = [], array $extra = []): int
    {
        return $this->websiteProduct('minecraft', $name, $price, $config + [
            'location_id' => 1, 'memory_mb' => 4096, 'swap_mb' => 0, 'disk_mb' => 20480, 'cpu_percent' => 100, 'io' => 500, 'databases' => 1, 'allocations' => 1, 'backups' => 1,
        ] + ($game === null ? ['egg_id' => 5, 'nest_id' => 1] : []), $extra + ['game_id' => $game]);
    }

    /**
     * @return array<string, string>
     */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Satisfactory', 'slug' => 'satisfactory', 'short_description' => 'Build factories together.', 'description' => "## Factories\nWith **friends**.",
            'sort_order' => '3', 'is_active' => '1', 'nest_id' => '', 'egg_id' => '20', 'docker_image' => '', 'environment' => '{"MAX_PLAYERS": "8"}',
            'min_memory_gb' => '8', 'min_disk_gb' => '20', 'min_cpu_cores' => '2', 'startup_notes' => 'The first start takes a few minutes.',
        ];
    }

    public function testStaffNeedProductPermissionsToManageGames(): void
    {
        $this->actingAs($this->staffWith([]));
        self::assertSame(403, $this->get('/admin/games')->status());

        // products.view: the list and the form, but no changes.
        $viewer = $this->staffWith(['products.view']);
        $this->actingAs($viewer);
        $id = $this->game('Minecraft', 'minecraft');
        self::assertSame(200, $this->get('/admin/games')->status());
        self::assertStringContainsString('Minecraft', $this->get('/admin/games/' . $id)->body());
        self::assertSame(403, $this->post('/admin/games', $this->form())->status());
        self::assertSame(403, $this->get('/admin/games/create')->status());
        self::assertSame(403, $this->post('/admin/games/' . $id, $this->form())->status());
        self::assertSame(403, $this->post('/admin/games/' . $id . '/delete')->status());
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games'));

        // Customers never reach the administration.
        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->get('/admin/games')->status());
    }

    public function testAdministratorsCreateEditAndDeleteGames(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $response = $this->postFile('/admin/games', 'image', $this->png(), $this->form());
        $id = (int) $this->db->fetchValue("SELECT id FROM nx_games WHERE slug = 'satisfactory'");
        $this->assertRedirect($response, '/admin/games/' . $id);
        $game = $this->db->fetchOne('SELECT * FROM nx_games WHERE id = ?', [$id]) ?? [];
        self::assertSame([8192, 20480, 200, 20, null], [(int) $game['min_memory_mb'], (int) $game['min_disk_mb'], (int) $game['min_cpu_percent'], (int) $game['egg_id'], $game['nest_id']]);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}\.png$/', (string) $game['image']);
        self::assertFileExists($this->imageDir . '/' . $game['image']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.created' AND target_id = ?", [$id]));

        // Unique address, JSON object only, image checked by content.
        $this->post('/admin/games', $this->form(['name' => 'Copy']));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_games WHERE slug = 'satisfactory'"));
        foreach (['["a"]', '"text"', '{"A": {"nested": 1}}', '{"bad key": "x"}'] as $environment) {
            $this->post('/admin/games', $this->form(['slug' => 'env-test', 'environment' => $environment]));
            self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_games WHERE slug = 'env-test'"), $environment);
        }
        $this->postFile('/admin/games', 'image', '<svg xmlns="http://www.w3.org/2000/svg"></svg>', $this->form(['slug' => 'svg-test']));
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_games WHERE slug = 'svg-test'"));

        // Editing; removing the image deletes the file.
        $this->post('/admin/games/' . $id, $this->form(['name' => 'Satisfactory 1.0', 'remove_image' => '1']));
        self::assertSame(['name' => 'Satisfactory 1.0', 'image' => null], $this->db->fetchOne('SELECT name, image FROM nx_games WHERE id = ?', [$id]));
        self::assertFileDoesNotExist($this->imageDir . '/' . $game['image']);

        // A game with products cannot be deleted; without, it can.
        $product = $this->package('Satisfactory 12 GB', 1499, $id, ['memory_mb' => 12288, 'cpu_percent' => 400]);
        $this->post('/admin/games/' . $id . '/delete');
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games WHERE id = ?', [$id]));
        $this->db->update('nx_products', ['game_id' => null], ['id' => $product]);
        $this->post('/admin/games/' . $id . '/delete');
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_games WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'game.deleted' AND target_id = ?", [$id]));
    }

    public function testCoverImagesArePublicOnlyForActiveGames(): void
    {
        $store = $this->app->container()->get(GameImageStore::class);
        $path = (string) tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $this->png());
        $name = $store->store(['tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);
        $id = $this->game('Rust', 'rust', ['image' => $name]);

        $response = $this->get('/media/games/' . $name);
        self::assertSame(200, $response->status());
        self::assertSame('image/png', $response->header('Content-Type'));
        self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
        self::assertStringStartsWith('attachment', (string) $response->header('Content-Disposition'));
        self::assertSame("default-src 'none'; sandbox", $response->header('Content-Security-Policy'));

        $this->db->update('nx_games', ['is_active' => 0], ['id' => $id]);
        self::assertSame(404, $this->get('/media/games/' . $name)->status(), 'Inactive game: not public.');
        $this->actingAs($this->staffWith(['products.view']));
        self::assertSame(200, $this->get('/media/games/' . $name)->status(), 'Staff see it in the form.');
        self::assertSame(404, $this->get('/media/games/' . str_repeat('a', 32) . '.png')->status());
        self::assertSame(404, $this->get('/media/games/../games.png')->status());
    }

    public function testTheProductFormAssignsAGameAndChecksEggAndMinimum(): void
    {
        $game = $this->game('Valheim', 'valheim', ['min_memory_mb' => 4096, 'min_cpu_percent' => 200]);
        $this->actingAs($this->createUser(Role::ADMIN));
        $form = [
            'category' => 'minecraft', 'name' => 'Valheim 4 GB', 'slug' => 'valheim-4', 'price' => '7.99', 'setup_fee' => '0', 'currency' => 'EUR', 'billing_cycle' => 'monthly', 'tax_rate' => '19',
            'is_visible' => '1', 'is_active' => '1', 'auto_provision' => '0', 'config_nest_id' => '', 'config_egg_id' => '', 'config_location_id' => '1', 'config_memory_mb' => '4096', 'config_swap_mb' => '0',
            'config_disk_mb' => '10240', 'config_cpu_percent' => '200', 'config_io' => '500', 'config_databases' => '0', 'config_allocations' => '1', 'config_backups' => '1', 'config_docker_image' => '', 'config_environment' => '',
        ];
        self::assertStringContainsString('name="game_id"', $this->get('/admin/products/create?category=minecraft')->body());

        // Without a game the product needs its own egg (as before).
        $this->post('/admin/products', $form);
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_products WHERE slug = 'valheim-4'"));
        // Below the minimum of the game.
        $this->post('/admin/products', ['game_id' => (string) $game, 'config_cpu_percent' => '100'] + $form);
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_products WHERE slug = 'valheim-4'"));
        $this->post('/admin/products', $form + ['game_id' => '999999']);
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_products WHERE slug = 'valheim-4'"));

        $this->post('/admin/products', $form + ['game_id' => (string) $game]);
        self::assertSame($game, (int) $this->db->fetchValue("SELECT game_id FROM nx_products WHERE slug = 'valheim-4'"));
        // A product with its own egg and no game still works.
        $this->post('/admin/products', ['slug' => 'legacy-mc', 'config_egg_id' => '5', 'config_nest_id' => '1'] + $form);
        self::assertNull($this->db->fetchValue("SELECT game_id FROM nx_products WHERE slug = 'legacy-mc'"));
        self::assertSame(5, json_decode((string) $this->db->fetchValue("SELECT provisioning_config FROM nx_products WHERE slug = 'legacy-mc'"), true)['egg_id']);
        self::assertStringContainsString('Game server', $this->get('/admin/products/create')->body(), 'The category is called "Game server".');
    }

    public function testTheGamePickerAndThePagesOfTheGames(): void
    {
        $minecraft = $this->game('Minecraft', 'minecraft', ['sort_order' => 1]);
        $rust = $this->game('Rust', 'rust', ['sort_order' => 2]);
        $ark = $this->game('ARK', 'ark', ['sort_order' => 3]);
        $hidden = $this->game('Hidden game', 'hidden-game', ['is_active' => 0]);
        $this->game('No products', 'no-products');
        $this->package('Minecraft S', 499, $minecraft, [], ['promo_bp' => 2000, 'promo_starts_at' => '2020-01-01 00:00:00', 'promo_ends_at' => '2099-01-01 00:00:00']);
        $this->package('Minecraft L', 1499, $minecraft, ['databases' => 2, 'allocations' => 3, 'backups' => 5, 'cpu_percent' => 400]);
        $this->package('Rust Basic', 2499, $rust, [], ['billing_cycle' => 'quarterly']);
        $this->package('Rust Monthly', 599, $rust);
        $this->package('ARK Survival', 2499, $ark, [], ['stock' => 0]);
        $this->package('Secret Server', 999, $hidden);
        $this->package('Legacy Server', 899, null);

        $page = $this->get('/products/gameserver')->body();
        self::assertStringContainsString('Choose your game', $page);
        foreach (['minecraft', 'rust', 'ark'] as $slug) {
            self::assertStringContainsString('href="/products/gameserver/' . $slug . '"', $page);
        }
        self::assertStringNotContainsString('/products/gameserver/hidden-game', $page);
        self::assertStringNotContainsString('/products/gameserver/no-products', $page);
        self::assertStringNotContainsString('Secret Server', $page, 'Products of an inactive game are hidden with it.');
        // Lowest price incl. promotion and VAT: 4.99 − 20 % = 3.99 → 4.75; per month: 5.99 → €7.13 beats 24.99 per quarter.
        self::assertStringContainsString('€4.75', $page);
        self::assertStringContainsString('€7.13', $page);
        self::assertMatchesRegularExpression('#site-game-card is-sold-out" href="/products/gameserver/ark"#', $page);
        // Products without a game follow below the picker; packages of the games are on their pages.
        self::assertStringContainsString('More game servers', $page);
        self::assertStringContainsString('Legacy Server', $page);
        self::assertStringNotContainsString('Minecraft L', $page);

        $minecraftPage = $this->get('/products/gameserver/minecraft');
        self::assertSame(200, $minecraftPage->status());
        $body = $minecraftPage->body();
        self::assertStringContainsString('Minecraft server', $body);
        self::assertStringContainsString('Minecraft L', $body);
        self::assertStringNotContainsString('Rust Basic', $body);
        self::assertStringNotContainsString('Legacy Server', $body);
        // Singular and plural of the resources.
        self::assertStringContainsString('<span>1 database</span>', $body);
        self::assertStringContainsString('<span>1 additional port</span>', $body);
        self::assertStringContainsString('<span>1 backup</span>', $body);
        self::assertStringContainsString('<span>1 core</span>', $body);
        self::assertStringContainsString('2 databases', $body);
        self::assertStringContainsString('3 additional ports', $body);
        self::assertStringContainsString('<link rel="canonical" href="' . $this->url('/products/gameserver/minecraft') . '">', $body);
        $offers = $this->nodes($this->jsonLd($body), 'Product');
        self::assertSame(['Minecraft S', 'Minecraft L'], array_column($offers, 'name'));

        // Sold out: the page exists and says so.
        $arkPage = $this->get('/products/gameserver/ark')->body();
        self::assertStringContainsString('Available again soon', $arkPage);
        self::assertStringContainsString('site-btn-disabled', $arkPage);

        foreach (['hidden-game', 'no-products', 'unknown', 'Minecraft'] as $slug) {
            self::assertSame(404, $this->get('/products/gameserver/' . $slug)->status(), $slug);
        }

        // German: plural forms and the tab title shows the game, not "Gameserver" twice.
        $this->serverOverrides['HTTP_ACCEPT_LANGUAGE'] = 'de-DE,de;q=0.9';
        $german = $this->get('/products/gameserver/minecraft')->body();
        self::assertStringContainsString('<span>1 Datenbank</span>', $german);
        self::assertStringContainsString('<span>1 zusätzlicher Port</span>', $german);
        self::assertStringContainsString('<span>2 Datenbanken</span>', $german);
        self::assertStringContainsString('<span>1 Kern</span>', $german);
        self::assertStringContainsString('Minecraft-Server', $german);
    }

    public function testWithoutGamesTheGameServerPageIsUnchanged(): void
    {
        $this->package('Legacy Server', 899, null);
        $page = $this->get('/products/gameserver')->body();
        self::assertStringNotContainsString('Choose your game', $page);
        self::assertStringContainsString('Legacy Server', $page);
        self::assertStringContainsString('href="/store/', $page);
        self::assertSame(404, $this->get('/products/gameserver/minecraft')->status());
    }

    public function testConfiguratorTabsShowTheGameAndASingleCycleAsText(): void
    {
        $rust = $this->game('Rust', 'rust');
        $this->package('Rust Flex', 400, $rust, ['memory_mb' => 2048, 'cpu_percent' => 100, 'databases' => 0, 'allocations' => 0, 'backups' => 0, 'configurator' => true,
            'cfg_max_memory_gb' => 16, 'cfg_price_memory_gb' => '1.00', 'cfg_max_databases' => 3, 'cfg_price_database' => '0.30']);
        $this->package('Rust Basic', 1299, $rust);

        $body = $this->get('/products/gameserver/rust')->body();
        self::assertSame(2, substr_count($body, '<strong>Rust</strong>'), 'Both tabs are named after the game.');
        self::assertStringContainsString('<span>Configurator</span>', $body);
        self::assertStringContainsString('Configure your Rust server', $body);
        // One billing cycle: plain text with name and price instead of a select.
        self::assertStringContainsString('site-cycle-single', $body);
        self::assertMatchesRegularExpression('#Monthly – <span data-cycle-amount>€4\.76</span>#', $body);
        self::assertStringNotContainsString('data-cycle-select', $body);
        // The browser picks the singular or plural form of the configured value.
        self::assertStringContainsString('data-template="{n} databases" data-template-one="{n} database"', $body);
        self::assertStringContainsString('0 databases', $body);

        // Several cycles: the select names each cycle with its price.
        $this->db->run("UPDATE nx_products SET billing_cycles = '{\"annually\": 1000}' WHERE name = 'Rust Flex'");
        $body = $this->get('/products/gameserver/rust')->body();
        self::assertStringContainsString('data-cycle-select', $body);
        self::assertStringContainsString('data-label="Monthly"', $body);
        self::assertStringContainsString('data-label="Annually (−10 %)"', $body);
    }

    public function testTheSitemapListsThePagesOfActiveGames(): void
    {
        $minecraft = $this->game('Minecraft', 'minecraft');
        $hidden = $this->game('Hidden', 'hidden', ['is_active' => 0]);
        $this->game('Empty', 'empty');
        $this->package('Minecraft S', 499, $minecraft);
        $this->package('Hidden S', 499, $hidden);

        $sitemap = $this->get('/sitemap.xml')->body();
        self::assertStringContainsString('<loc>' . $this->url('/products/gameserver') . '</loc>', $sitemap);
        self::assertStringContainsString('<loc>' . $this->url('/products/gameserver/minecraft') . '</loc>', $sitemap);
        self::assertStringNotContainsString('/products/gameserver/hidden', $sitemap);
        self::assertStringNotContainsString('/products/gameserver/empty', $sitemap);
    }

    public function testTheStoreShowsGamesFirst(): void
    {
        $minecraft = $this->game('Minecraft', 'minecraft');
        $rust = $this->game('Rust', 'rust');
        $hidden = $this->game('Hidden', 'hidden', ['is_active' => 0]);
        $this->package('Minecraft S', 499, $minecraft);
        $this->package('Minecraft L', 1499, $minecraft);
        $this->package('Rust Basic', 1299, $rust);
        $this->package('Secret Server', 999, $hidden);
        $this->package('Legacy Server', 899, null);
        $this->actingAs($this->createUser());

        $store = $this->get('/store', ['group' => 'gameserver'])->body();
        self::assertStringContainsString('href="/store?group=gameserver&amp;game=minecraft"', $store);
        self::assertStringContainsString('href="/store?group=gameserver&amp;game=rust"', $store);
        self::assertStringContainsString('2 offers', $store);
        self::assertStringContainsString('1 offer<', $store);
        self::assertStringNotContainsString('Minecraft L', $store, 'Packages are on the page of the game.');
        self::assertStringNotContainsString('Secret Server', $store);
        self::assertStringContainsString('Legacy Server', $store);
        self::assertStringContainsString('href="/store?group=gameserver"', $this->get('/store')->body(), 'The group is in the menu.');

        $game = $this->get('/store', ['group' => 'gameserver', 'game' => 'minecraft'])->body();
        self::assertStringContainsString('Minecraft S', $game);
        self::assertStringContainsString('Minecraft L', $game);
        self::assertStringNotContainsString('Rust Basic', $game);
        self::assertStringNotContainsString('Legacy Server', $game);
        self::assertSame(404, $this->get('/store', ['game' => 'hidden'])->status());
        self::assertSame(404, $this->get('/store', ['game' => '../x'])->status());

        // A search shows the packages directly, with their game.
        $search = $this->get('/store', ['search' => 'Rust'])->body();
        self::assertStringContainsString('Rust Basic', $search);
    }

    public function testOrdersAndServicesKeepTheGame(): void
    {
        $minecraft = $this->game('Minecraft', 'minecraft', ['startup_notes' => 'The first start downloads the world.']);
        $product = $this->package('Minecraft S', 499, $minecraft);
        $legacy = $this->package('Legacy Server', 899, null);
        $customer = $this->createUser();
        $orders = $this->app->container()->get(OrderService::class);
        $order = $orders->place($customer, $product, ['server_name' => 'Survival'], '127.0.0.1');
        $legacyOrder = $orders->place($customer, $legacy, ['server_name' => 'Old'], '127.0.0.1');
        self::assertSame(['game_id' => $minecraft, 'game_name' => 'Minecraft'], $this->db->fetchOne('SELECT game_id, game_name FROM nx_order_items WHERE order_id = ?', [$order['order_id']]));
        self::assertSame(['game_id' => null, 'game_name' => null], $this->db->fetchOne('SELECT game_id, game_name FROM nx_order_items WHERE order_id = ?', [$legacyOrder['order_id']]));

        foreach ([$order, $legacyOrder] as $placed) {
            $total = (int) $this->db->fetchValue('SELECT total FROM nx_invoices WHERE id = ?', [$placed['invoice_id']]);
            $this->app->container()->get(PaymentService::class)->recordPayment('manual', 'bank-' . $placed['order_id'], (int) $placed['invoice_id'], $total, 'EUR');
            $this->app->container()->get(ProvisioningService::class)->fulfilOrder((int) $placed['order_id']);
        }
        // Renaming the game later does not change what was ordered.
        $this->app->container()->get(GameRepository::class)->save($minecraft, ['name' => 'Minecraft Java']);
        $serviceId = (int) $this->db->fetchValue('SELECT s.id FROM nx_services s JOIN nx_order_items oi ON oi.id = s.order_item_id WHERE oi.order_id = ?', [$order['order_id']]);
        self::assertSame(['game_id' => $minecraft, 'game_name' => 'Minecraft'], $this->db->fetchOne('SELECT game_id, game_name FROM nx_services WHERE id = ?', [$serviceId]));

        $this->actingAs($customer);
        $list = $this->get('/services')->body();
        self::assertStringContainsString('Game server · Minecraft', $list);
        self::assertStringContainsString('<td>Game server</td>', $list, 'A game server without a game.');
        $show = $this->get('/services/' . $serviceId)->body();
        self::assertStringContainsString('The first start downloads the world.', $show);

        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('Game server · Minecraft', $this->get('/admin/services')->body());
        self::assertStringContainsString('Game server · Minecraft', $this->get('/admin/services/' . $serviceId)->body());
        self::assertStringContainsString('Game: Minecraft', $this->get('/admin/orders/' . $order['order_id'])->body());
    }

    public function testPackageChangesStayWithTheGame(): void
    {
        $minecraft = $this->game('Minecraft', 'minecraft');
        $rust = $this->game('Rust', 'rust');
        $small = $this->package('Minecraft S', 499, $minecraft, [], ['upgrade_group' => 'games']);
        $this->package('Minecraft L', 1499, $minecraft, ['memory_mb' => 8192], ['upgrade_group' => 'games']);
        $this->package('Rust Basic', 1299, $rust, [], ['upgrade_group' => 'games']);
        $this->package('Legacy Server', 899, null, [], ['upgrade_group' => 'games']);
        $customer = $this->createUser();
        $order = $this->app->container()->get(OrderService::class)->place($customer, $small, ['server_name' => 'Survival'], '127.0.0.1');
        $total = (int) $this->db->fetchValue('SELECT total FROM nx_invoices WHERE id = ?', [$order['invoice_id']]);
        $this->app->container()->get(PaymentService::class)->recordPayment('manual', 'bank-pc', (int) $order['invoice_id'], $total, 'EUR');
        $this->app->container()->get(ProvisioningService::class)->fulfilOrder((int) $order['order_id']);
        $serviceId = (int) $this->db->fetchValue('SELECT s.id FROM nx_services s JOIN nx_order_items oi ON oi.id = s.order_item_id WHERE oi.order_id = ?', [$order['order_id']]);
        $this->db->update('nx_services', ['status' => 'active'], ['id' => $serviceId]);

        // Staff may switch to any product of the category – but only of the same game.
        $service = $this->app->container()->get(\Nebrix\Service\ServiceRepository::class)->find($serviceId) ?? throw new \RuntimeException('missing');
        $targets = array_map(static fn (array $t): string => (string) $t['product']['name'], $this->app->container()->get(\Nebrix\Service\ServiceChangeService::class)->adminTargets($service, $customer));
        self::assertContains('Minecraft L', $targets);
        self::assertNotContains('Rust Basic', $targets);
        self::assertNotContains('Legacy Server', $targets);
    }

    public function testProductsOfAnInactiveGameCannotBeOrderedAnywhere(): void
    {
        $this->app->container()->get(\Nebrix\Settings\SettingsRepository::class)->set('api.enabled', true);
        $games = $this->app->container()->get(GameRepository::class);
        $orders = $this->app->container()->get(OrderService::class);
        $minecraft = $this->game('Minecraft', 'minecraft');
        $hidden = $this->game('Hidden', 'hidden', ['is_active' => 0]);
        $secret = $this->package('Secret Server', 999, $hidden);
        $small = $this->package('Minecraft S', 499, $minecraft, ['configurator' => true, 'cfg_max_memory_gb' => 16, 'cfg_price_memory_gb' => '1.00'], ['upgrade_group' => 'games']);
        $large = $this->package('Minecraft L', 1499, $minecraft, ['memory_mb' => 8192], ['upgrade_group' => 'games']);
        $legacy = $this->package('Legacy Server', 899, null);
        $slug = (string) $this->db->fetchValue('SELECT slug FROM nx_products WHERE id = ?', [$secret]);
        $customer = $this->createUser();

        // Store: neither the order page nor the order (the slug is enough to try).
        $this->actingAs($customer);
        self::assertSame(404, $this->get('/store/' . $slug)->status());
        self::assertSame(404, $this->post('/store/' . $slug, ['accept_terms' => '1', 'server_name' => 'Evil'])->status());
        // Order service (also used by the REST API and the cart).
        try {
            $orders->place($customer, $secret, ['server_name' => 'Evil'], '127.0.0.1');
            self::fail('A product of an inactive game was ordered.');
        } catch (\Nebrix\Billing\OrderException $exception) {
            self::assertSame('This product is not available.', $exception->getMessage());
        }
        // Cart: cannot be added; an item added while the game was active cannot be checked out.
        $this->post('/cart/items', ['product_id' => (string) $secret, 'server_name' => 'Evil']);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_cart_items'));
        $this->assertRedirect($this->post('/cart/items', ['product_id' => (string) $small, 'server_name' => 'Survival']), '/cart');
        $this->assertRedirect($this->post('/cart/items', ['product_id' => (string) $legacy, 'server_name' => 'Old']), '/cart');
        self::assertSame(1, preg_match('/name="total" value="(\d+)"/', $this->get('/cart')->body(), $match));
        $games->save($minecraft, ['is_active' => 0]);
        self::assertStringContainsString('This product is not available.', $this->get('/cart')->body());
        $this->post('/cart/checkout', ['accept_terms' => '1', 'total' => $match[1]]);
        self::assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_cart_items'), 'The cart is kept.');
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_orders WHERE user_id = ?', [$customer->id]), 'Nothing was ordered.');
        // The order transaction checks the game again (deactivated after the checks before it).
        $games->save($minecraft, ['is_active' => 1]);
        $line = $orders->prepareLine($customer, $orders->orderable($customer, $small), ['server_name' => 'Survival'], null);
        $games->save($minecraft, ['is_active' => 0]);
        $submit = new \ReflectionMethod(OrderService::class, 'submit');
        try {
            $submit->invoke($orders, $customer, [$line], '127.0.0.1', null);
            self::fail('The order transaction accepted a product of an inactive game.');
        } catch (\Nebrix\Billing\OrderException $exception) {
            self::assertSame('This product is not available.', $exception->getMessage());
        }

        // REST API: not listed, not shown, not orderable.
        $token = $this->app->container()->get(\Nebrix\Api\ApiTokenService::class)->create($customer, 'Test', ['products:read', 'orders:create'], 30, [], '127.0.0.1')['secret'];
        $api = fn (string $method, string $uri, ?array $json = null): \Nebrix\Http\Response => $this->app->handle(\Nebrix\Http\Request::create($method, $uri, [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token] + ($json !== null ? ['CONTENT_TYPE' => 'application/json'] : []), $json !== null ? (string) json_encode($json) : ''));
        $listed = array_column((array) (json_decode($api('GET', '/api/v1/products?per_page=100')->body(), true)['data'] ?? []), 'id');
        self::assertContains($legacy, $listed);
        foreach ([$secret, $small, $large] as $id) {
            self::assertNotContains($id, $listed);
            self::assertSame(404, $api('GET', '/api/v1/products/' . $id)->status());
        }
        self::assertSame(404, $api('POST', '/api/v1/orders', ['product_id' => $secret, 'accept_terms' => true, 'options' => ['server_name' => 'Evil']])->status());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_orders WHERE user_id = ?', [$customer->id]));

        // A service of the game keeps running and renewing, but cannot change to a package of the inactive game.
        $games->save($minecraft, ['is_active' => 1]);
        $order = $orders->place($customer, $small, ['server_name' => 'Survival'], '127.0.0.1');
        $total = (int) $this->db->fetchValue('SELECT total FROM nx_invoices WHERE id = ?', [$order['invoice_id']]);
        $this->app->container()->get(PaymentService::class)->recordPayment('manual', 'bank-inactive', (int) $order['invoice_id'], $total, 'EUR');
        $this->app->container()->get(ProvisioningService::class)->fulfilOrder((int) $order['order_id']);
        $serviceId = (int) $this->db->fetchValue('SELECT s.id FROM nx_services s JOIN nx_order_items oi ON oi.id = s.order_item_id WHERE oi.order_id = ?', [$order['order_id']]);
        $this->db->update('nx_services', ['status' => 'active'], ['id' => $serviceId]);
        $services = $this->app->container()->get(\Nebrix\Service\ServiceRepository::class);
        $changes = $this->app->container()->get(\Nebrix\Service\ServiceChangeService::class);
        $service = $services->find($serviceId) ?? throw new \RuntimeException('missing');
        self::assertContains('Minecraft L', array_map(static fn (array $t): string => (string) $t['product']['name'], $changes->adminTargets($service, $customer)));
        self::assertNotNull($changes->configurationRanges($service));

        $games->save($minecraft, ['is_active' => 0]);
        self::assertSame([], $changes->adminTargets($service, $customer), 'Not even staff switch to a package of an inactive game.');
        self::assertSame([], $changes->options($service, $customer)['targets']);
        try {
            $changes->request($service, $customer, $large, null, '127.0.0.1', true, true);
            self::fail('Changed to a package of an inactive game.');
        } catch (\Nebrix\Service\ServiceChangeException $exception) {
            self::assertSame('This package is not available for your service.', $exception->getMessage());
        }
        self::assertNull($changes->configurationRanges($service), 'No resource changes of a product of an inactive game.');
        try {
            $changes->configurationOffer($service, $customer, ['memory_gb' => '8']);
            self::fail('Offered new resources for a product of an inactive game.');
        } catch (\Nebrix\Service\ServiceChangeException $exception) {
            self::assertSame('The resources of this service cannot be changed here.', $exception->getMessage());
        }
        self::assertSame('active', $this->db->fetchValue('SELECT status FROM nx_services WHERE id = ?', [$serviceId]));
        self::assertNotNull($this->app->container()->get(\Nebrix\Billing\InvoiceService::class)->createRenewal($service), 'Renewals continue.');

        // Active again: orderable again.
        $games->save($hidden, ['is_active' => 1]);
        self::assertSame(200, $this->get('/store/' . $slug)->status());
        self::assertContains($secret, array_column((array) (json_decode($api('GET', '/api/v1/products?per_page=100')->body(), true)['data'] ?? []), 'id'));
    }

    private function url(string $path): string
    {
        return rtrim($this->app->container()->get(Config::class)->string('app.url'), '/') . $path;
    }
}
