<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use GuzzleHttp\ClientInterface;
use Nebrix\Billing\Cart\CartService;
use Nebrix\Core\Config;
use Nebrix\Game\GameRepository;
use Nebrix\Game\GameVariantRepository;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Live\Mods\ModInstaller;
use Nebrix\Payment\PaymentService;
use Nebrix\Provisioning\ProvisioningService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\ServiceRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakePterodactyl;
use Nebrix\Website\CatalogCache;

/**
 * Server software at order and provisioning (fake Pterodactyl panel, tested
 * against a mock only): the select on the website, in the store and the
 * cart, server-side validation of the choice (tampered IDs, inactive
 * variants, variants of another game, minimum memory), the variant kept
 * with the order, invoice and service, the provisioning payload (egg,
 * nest, image, environment), the mod loader per variant and the cache of
 * the website catalog.
 */
final class GameVariantOrderTest extends FeatureTestCase
{
    private FakeHttp $http;

    private FakePterodactyl $panel;

    private int $integration;

    private int $game;

    /** @var array<string, int> variant IDs by name */
    private array $variants = [];

    /** @var array<string, int> product IDs */
    private array $products = [];

    private function setUpCatalog(int $version = 1): void
    {
        $this->http = new FakeHttp();
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $this->panel = (new FakePterodactyl($this->http, $version))
            ->egg(5, 'Vanilla Minecraft', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21'], ['VANILLA_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar'])
            ->egg(6, 'Paper', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21'], ['MINECRAFT_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar'])
            ->egg(7, 'Forge Minecraft', ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21', 'Java 17' => 'ghcr.io/pterodactyl/yolks:java_17'], ['MC_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar'])
            ->egg(12, 'Rust', ['Rust' => 'ghcr.io/parkervcp/games:rust'], ['MAX_PLAYERS' => '50'], 3);
        $this->integration = $container->get(IntegrationRepository::class)->create('pterodactyl', 'Games', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true, 'api_version' => (string) $version], ['application_api_key' => 'ptla_' . str_repeat('a', 40), 'client_api_key' => 'ptlc_' . str_repeat('b', 40)]);
        $games = $container->get(GameRepository::class);
        $this->game = $games->save(null, [
            'slug' => 'minecraft', 'name' => 'Minecraft', 'is_active' => 1, 'sort_order' => 0, 'nest_id' => 1, 'egg_id' => 5,
            'docker_image' => 'ghcr.io/pterodactyl/yolks:java_17', 'environment' => '{"VANILLA_VERSION": "1.21.1", "SERVER_JARFILE": "game.jar"}',
            'mods_enabled' => 1, 'mod_loader' => 'paper',
        ]);
        $rust = $games->save(null, ['slug' => 'rust', 'name' => 'Rust', 'is_active' => 1, 'sort_order' => 1, 'nest_id' => 3, 'egg_id' => 12]);
        $repo = $container->get(GameVariantRepository::class);
        $add = fn (int $game, int $egg, string $name, array $extra = []): int => $repo->save(null, $extra + [
            'game_id' => $game, 'integration_id' => $this->integration, 'nest_id' => $egg === 12 ? 3 : 1, 'egg_id' => $egg, 'name' => $name, 'description' => $name . ' server software',
            'sort' => $egg, 'is_default' => 0, 'active' => 1, 'available' => 1, 'egg_name' => $name, 'egg_images' => $this->panel->eggs[$egg]['images'] ?? [],
        ]);
        $this->variants = [
            'Vanilla' => $add($this->game, 5, 'Vanilla', ['is_default' => 1]),
            'Paper' => $add($this->game, 6, 'Paper', ['min_memory_mb' => 4096, 'mod_loader' => 'paper']),
            'Forge' => $add($this->game, 7, 'Forge', ['min_memory_mb' => 8192, 'docker_image' => 'ghcr.io/pterodactyl/yolks:java_17', 'mod_loader' => 'forge']),
            'Spigot' => $add($this->game, 8, 'Spigot', ['active' => 0]),
            'Gone' => $add($this->game, 9, 'Gone', ['available' => 0]),
            'Rust' => $add($rust, 12, 'Rust', ['is_default' => 1]),
        ];
        $this->products = [
            'mc-2' => $this->product('Minecraft 2 GB', 299, 2),
            'mc-4' => $this->product('Minecraft 4 GB', 499, 4),
            'mc-8' => $this->product('Minecraft 8 GB', 899, 8),
            'mc-own' => $this->product('Minecraft Own Egg', 599, 8, ['egg_id' => 5, 'nest_id' => 1]),
            'mc-flex' => $this->product('Minecraft Flex', 199, 2, ['configurator' => true, 'cfg_max_memory_gb' => 16, 'cfg_price_memory_gb' => '1.00']),
            'rust' => $this->product('Rust 8 GB', 1299, 8, [], $rust),
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function product(string $name, int $price, int $memoryGb, array $config = [], ?int $game = null): int
    {
        return $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'minecraft', 'name' => $name, 'slug' => strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $name)), 'price' => $price, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 1, 'integration_id' => $this->integration, 'game_id' => $game ?? $this->game,
            'provisioning_config' => $config + ['location_id' => 2, 'memory_mb' => $memoryGb * 1024, 'swap_mb' => 0, 'disk_mb' => 20480, 'cpu_percent' => 200, 'io' => 500, 'databases' => 0, 'allocations' => 0, 'backups' => 1,
                'environment' => '{"SERVER_JARFILE": "product.jar"}'],
            'website_line' => 'Pakete',
        ]);
    }

    private function slug(string $key): string
    {
        return (string) $this->db->fetchValue('SELECT slug FROM nx_products WHERE id = ?', [$this->products[$key]]);
    }

    /**
     * @param array<string, string> $data
     */
    private function order(string $product, array $data = []): \Nebrix\Http\Response
    {
        return $this->post('/store/' . $this->slug($product), $data + ['accept_terms' => '1', 'start_immediately' => '1', 'server_name' => 'Survival']);
    }

    private function orders(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_orders');
    }

    /**
     * Number of <option> elements of the software select of a card (0 = no select).
     */
    private static function softwareSelect(string $html, int $productId): string
    {
        return preg_match('#<select id="software-' . $productId . '"[^>]*>(.*?)</select>#s', $html, $match) === 1 ? $match[1] : '';
    }

    public function testWebsiteCardsOfferTheSoftwareTheirMemoryAllows(): void
    {
        $this->setUpCatalog();
        $page = $this->get('/products/gameserver/minecraft')->body();

        self::assertSame('', self::softwareSelect($page, $this->products['mc-2']), 'One fitting variant: no select.');
        $four = self::softwareSelect($page, $this->products['mc-4']);
        self::assertStringContainsString('>Vanilla<', $four);
        self::assertStringContainsString('>Paper<', $four);
        self::assertStringNotContainsString('Forge', $four, 'Forge needs 8 GB.');
        $eight = self::softwareSelect($page, $this->products['mc-8']);
        foreach (['Vanilla', 'Paper', 'Forge'] as $name) {
            self::assertStringContainsString('>' . $name . '<', $eight);
        }
        self::assertStringNotContainsString('Spigot', $page, 'Inactive variants are not offered.');
        self::assertStringNotContainsString('>Gone<', $page, 'Variants whose egg disappeared are not offered.');
        self::assertMatchesRegularExpression('#value="' . $this->variants['Vanilla'] . '" selected#', $eight, 'The default is preselected.');
        self::assertSame('', self::softwareSelect($page, $this->products['mc-own']), 'A product with its own egg offers no choice.');
        // The configurator lists every variant with its minimum memory (the slider starts there).
        $flex = self::softwareSelect($page, $this->products['mc-flex']);
        self::assertStringContainsString('data-min-memory="8"', $flex);
        self::assertStringContainsString('Forge · from 8 GB memory', $flex);
        self::assertStringContainsString('data-software-memory="#cfg-' . $this->products['mc-flex'] . '-memory_gb"', $page);
        // A game with one variant: no select.
        self::assertSame('', self::softwareSelect($this->get('/products/gameserver/rust')->body(), $this->products['rust']));
    }

    public function testOrderKeepsTheChosenSoftwareOnOrderInvoiceAndService(): void
    {
        $this->setUpCatalog();
        $customer = $this->createUser();
        $this->actingAs($customer);

        $page = $this->get('/store/' . $this->slug('mc-4'), ['server_software' => (string) $this->variants['Paper']])->body();
        self::assertMatchesRegularExpression('#<option value="' . $this->variants['Paper'] . '" selected>Paper</option>#', $page, 'The choice of the website is preselected.');
        self::assertStringNotContainsString('>Forge<', $page);

        $response = $this->order('mc-4', ['server_software' => (string) $this->variants['Paper']]);
        self::assertTrue($response->isRedirect());
        $item = $this->db->fetchOne('SELECT * FROM nx_order_items ORDER BY id DESC LIMIT 1') ?? [];
        self::assertSame([$this->variants['Paper'], 'Paper'], [(int) $item['game_variant_id'], $item['game_variant_name']]);
        self::assertSame($this->variants['Paper'], json_decode((string) $item['options'], true)['server_software']);
        self::assertStringContainsString('Server software: Paper', (string) $item['description']);
        $invoiceLine = (string) $this->db->fetchValue('SELECT description FROM nx_invoice_items ORDER BY id DESC LIMIT 1');
        self::assertStringContainsString('Server software: Paper', $invoiceLine);

        // Paid and set up: the service keeps the software (also after a rename).
        $service = $this->fulfil((int) $item['order_id']);
        $this->db->run("UPDATE nx_game_variants SET name = 'Paper MC' WHERE id = ?", [$this->variants['Paper']]);
        $row = $this->db->fetchOne('SELECT game_variant_id, game_variant_name FROM nx_services WHERE id = ?', [$service]) ?? [];
        self::assertSame([$this->variants['Paper'], 'Paper'], [(int) $row['game_variant_id'], $row['game_variant_name']]);
        self::assertStringContainsString('Game server · Minecraft · Paper', $this->get('/services/' . $service)->body());

        // Without a choice: the default variant.
        $this->order('mc-8');
        self::assertSame('Vanilla', $this->db->fetchValue('SELECT game_variant_name FROM nx_order_items ORDER BY id DESC LIMIT 1'));
    }

    public function testTamperedOrInvalidChoicesAreRefused(): void
    {
        $this->setUpCatalog();
        $this->actingAs($this->createUser());

        foreach ([
            'variant of another game' => ['mc-8', (string) $this->variants['Rust']],
            'inactive variant' => ['mc-8', (string) $this->variants['Spigot']],
            'egg no longer in Pterodactyl' => ['mc-8', (string) $this->variants['Gone']],
            'unknown ID' => ['mc-8', '999999'],
            'not a number' => ['mc-8', '1 OR 1=1'],
            'needs more memory' => ['mc-4', (string) $this->variants['Forge']],
            'product with its own egg' => ['mc-own', (string) $this->variants['Paper']],
        ] as $case => [$product, $variant]) {
            $this->order($product, ['server_software' => $variant]);
            self::assertSame(0, $this->orders(), $case);
        }
        // The configurator: Forge needs 8 GB memory.
        $this->order('mc-flex', ['server_software' => (string) $this->variants['Forge'], 'memory_gb' => '4']);
        self::assertSame(0, $this->orders());
        $this->order('mc-flex', ['server_software' => (string) $this->variants['Forge'], 'memory_gb' => '8']);
        self::assertSame(1, $this->orders());
        self::assertSame('Forge', $this->db->fetchValue('SELECT game_variant_name FROM nx_order_items ORDER BY id DESC LIMIT 1'));
    }

    public function testTheConfiguratorStartsAtTheMinimumOfTheChosenSoftware(): void
    {
        $this->setUpCatalog();
        $this->actingAs($this->createUser());

        $page = $this->get('/store/' . $this->slug('mc-flex'), ['server_software' => (string) $this->variants['Forge'], 'memory_gb' => '2'])->body();
        self::assertMatchesRegularExpression('#id="cfg-memory_gb" type="range" name="memory_gb" min="8"#', $page);
        self::assertStringContainsString('name="memory_gb" value="8"', $page, 'The memory was raised to the minimum of Forge.');
        // The summary names the raised memory.
        self::assertStringContainsString('8 GB memory', $page);
    }

    public function testDefaultFallsBackToAVariantThatFitsTheMemory(): void
    {
        $this->setUpCatalog();
        $this->db->run('UPDATE nx_game_variants SET is_default = IF(id = ?, 1, 0) WHERE game_id = ?', [$this->variants['Forge'], $this->game]);
        $this->actingAs($this->createUser());
        $this->order('mc-2');
        self::assertSame('Vanilla', $this->db->fetchValue('SELECT game_variant_name FROM nx_order_items ORDER BY id DESC LIMIT 1'));
        $this->order('mc-8');
        self::assertSame('Forge', $this->db->fetchValue('SELECT game_variant_name FROM nx_order_items ORDER BY id DESC LIMIT 1'));
    }

    public function testCartShowsTheSoftwareAndRefusesAVariantDeactivatedMeanwhile(): void
    {
        $this->setUpCatalog();
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->post('/cart/items', ['product_id' => (string) $this->products['mc-8'], 'server_name' => 'Modded', 'server_software' => (string) $this->variants['Forge'], 'cycle' => 'monthly']);
        self::assertSame(1, $this->app->container()->get(CartService::class)->count($customer->id));
        $cart = $this->get('/cart')->body();
        self::assertMatchesRegularExpression('#<dt>Server software</dt><dd>Forge</dd>#', $cart);

        // A tampered variant is never put into the cart.
        $this->post('/cart/items', ['product_id' => (string) $this->products['mc-8'], 'server_name' => 'Evil', 'server_software' => (string) $this->variants['Rust']]);
        self::assertSame(1, $this->app->container()->get(CartService::class)->count($customer->id));

        $this->db->run('UPDATE nx_game_variants SET active = 0 WHERE id = ?', [$this->variants['Forge']]);
        $this->post('/cart/checkout', ['accept_terms' => '1', 'start_immediately' => '1', 'total' => '1069']);
        self::assertSame(0, $this->orders(), 'The deactivated software is not ordered.');
        self::assertStringContainsString('Choose one of the offered server software variants.', $this->get('/cart')->body());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function panelVersions(): array
    {
        return ['Pterodactyl 1.x' => [1], 'Pterodactyl 2.x' => [2]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('panelVersions')]
    public function testProvisioningUsesTheEggImageAndEnvironmentOfTheVariant(int $version): void
    {
        $this->setUpCatalog($version);
        $this->actingAs($this->createUser());

        // Forge: egg 7 (another egg than the game's): variant image, egg defaults + product values – never the game's values.
        $this->order('mc-8', ['server_software' => (string) $this->variants['Forge']]);
        $this->fulfil((int) $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'));
        $request = $this->lastServerRequest();
        self::assertSame(7, $request['egg']);
        self::assertSame('ghcr.io/pterodactyl/yolks:java_17', $request['docker_image']);
        self::assertSame(['MC_VERSION' => 'latest', 'SERVER_JARFILE' => 'product.jar'], $request['environment']);
        self::assertCount(1, $this->http->requests('GET', $version === 1 ? '/api/application/nests/1/eggs/7' : '/api/application/eggs/7'));

        // Vanilla: the game's egg, so the game's image and values apply (product values win).
        $this->order('mc-4', ['server_software' => (string) $this->variants['Vanilla']]);
        $this->fulfil((int) $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'));
        $request = $this->lastServerRequest();
        self::assertSame([5, 'ghcr.io/pterodactyl/yolks:java_17'], [$request['egg'], $request['docker_image']]);
        self::assertSame(['VANILLA_VERSION' => '1.21.1', 'SERVER_JARFILE' => 'product.jar'], $request['environment']);

        // A product with its own egg ignores variants (product-level egg wins).
        $this->order('mc-own');
        $this->fulfil((int) $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'));
        self::assertSame(5, $this->lastServerRequest()['egg']);
        self::assertNull($this->db->fetchValue('SELECT game_variant_id FROM nx_order_items ORDER BY id DESC LIMIT 1'));
    }

    public function testTheModInstallerFollowsTheLoaderOfTheVariant(): void
    {
        $this->setUpCatalog();
        $services = $this->app->container()->get(ServiceRepository::class);
        $installer = $this->app->container()->get(ModInstaller::class);
        $owner = $this->createUser();
        $service = function (?string $variant) use ($services, $owner): \Nebrix\Service\Service {
            $id = $services->create([
                'user_id' => $owner->id, 'integration_id' => $this->integration, 'category' => 'minecraft', 'name' => 'S', 'status' => 'active', 'billing_cycle' => 'monthly',
                'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'config' => [], 'game_id' => $this->game, 'game_name' => 'Minecraft',
                'game_variant_id' => $variant !== null ? $this->variants[$variant] : null, 'game_variant_name' => $variant,
            ]);
            $services->mergeRemote($id, ['server_id' => 5, 'identifier' => '1a7ce997']);

            return $services->find($id) ?? throw new \RuntimeException('missing');
        };

        self::assertSame(['forge', 'mods'], array_values(array_intersect_key($installer->settingsFor($service('Forge')) ?? [], ['loader' => 1, 'directory' => 1])));
        self::assertSame('paper', $installer->settingsFor($service('Paper'))['loader'] ?? null);
        self::assertNull($installer->settingsFor($service('Vanilla')), 'A variant without a loader has no installer.');
        self::assertSame('paper', $installer->settingsFor($service(null))['loader'] ?? null, 'Without a variant the loader of the game.');
        $this->db->run("UPDATE nx_game_variants SET mod_loader = 'velocity' WHERE id = ?", [$this->variants['Vanilla']]);
        self::assertSame(['velocity', 'plugins'], array_values(array_intersect_key($installer->settingsFor($service('Vanilla')) ?? [], ['loader' => 1, 'directory' => 1])));
    }

    public function testPackageChangesKeepTheMemoryTheSoftwareNeeds(): void
    {
        $this->setUpCatalog();
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->order('mc-flex', ['server_software' => (string) $this->variants['Forge'], 'memory_gb' => '10']);
        $service = $this->fulfil((int) $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'));
        $changes = $this->app->container()->get(\Nebrix\Service\ServiceChangeService::class);
        $model = $this->app->container()->get(ServiceRepository::class)->find($service) ?? throw new \RuntimeException('missing');

        try {
            $changes->configurationOffer($model, $customer, ['memory_gb' => '6']);
            self::fail('Forge needs 8 GB memory.');
        } catch (\Nebrix\Security\ValidationException $exception) {
            self::assertSame('The server software of this server needs more memory.', $exception->first());
        }
        self::assertSame(['memory_gb' => 8], array_intersect_key($changes->configurationOffer($model, $customer, ['memory_gb' => '8'])['configuration'], ['memory_gb' => 1]));
    }

    public function testConfiguratorTargetsAreOnlyOfferedWhenTheirIncludedMemoryFitsTheSoftware(): void
    {
        $this->setUpCatalog();
        $this->db->run("UPDATE nx_products SET upgrade_group = 'minecraft' WHERE game_id = ?", [$this->game]);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->order('mc-8', ['server_software' => (string) $this->variants['Forge']]);
        $service = $this->fulfil((int) $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'));
        $repo = $this->app->container()->get(ServiceRepository::class);
        $model = $repo->find($service) ?? throw new \RuntimeException('missing');
        $changes = $this->app->container()->get(\Nebrix\Service\ServiceChangeService::class);

        // "Minecraft Flex" includes 2 GB: a change would give Forge (min. 8 GB) 2 GB – not offered, refused.
        $targets = array_map(static fn (array $t): int => (int) $t['product']['id'], $changes->options($model, $customer)['targets']);
        self::assertNotContains($this->products['mc-4'], $targets);
        self::assertNotContains($this->products['mc-flex'], $targets);
        foreach (['mc-flex', 'mc-4'] as $key) {
            try {
                $changes->request($model, $customer, $this->products[$key], $customer->id, '127.0.0.1');
                self::fail($key . ' must be refused');
            } catch (\Nebrix\Service\ServiceChangeException) {
            }
        }
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_service_changes'));
        // Staff cannot pick it either.
        self::assertNotContains($this->products['mc-flex'], array_map(static fn (array $t): int => (int) $t['product']['id'], $changes->adminTargets($model, $customer)));

        // Without a minimum (Vanilla) the configurator stays a target.
        $this->db->run('UPDATE nx_services SET game_variant_id = ? WHERE id = ?', [$this->variants['Vanilla'], $service]);
        $model = $repo->find($service) ?? throw new \RuntimeException('missing');
        self::assertContains($this->products['mc-flex'], array_map(static fn (array $t): int => (int) $t['product']['id'], $changes->options($model, $customer)['targets']));
    }

    public function testAQueuedDowngradeNeverGoesBelowTheMinimumOfTheCurrentSoftware(): void
    {
        $this->setUpCatalog();
        $this->db->run("UPDATE nx_products SET upgrade_group = 'minecraft' WHERE game_id = ?", [$this->game]);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->order('mc-8', ['server_software' => (string) $this->variants['Vanilla']]);
        $service = $this->fulfil((int) $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'));
        $repo = $this->app->container()->get(ServiceRepository::class);
        $changes = $this->app->container()->get(\Nebrix\Service\ServiceChangeService::class);
        $down = $changes->request($repo->find($service) ?? throw new \RuntimeException(), $customer, $this->products['mc-4'], $customer->id, '127.0.0.1');
        self::assertSame('scheduled', $down['status']);

        // The software changed meanwhile (e.g. by staff in the database, or an older state): Forge needs 8 GB.
        $this->db->run("UPDATE nx_services SET game_variant_id = ?, game_variant_name = 'Forge' WHERE id = ?", [$this->variants['Forge'], $service]);
        $this->db->run("UPDATE nx_service_changes SET status = 'queued' WHERE id = ?", [$down['change_id']]);
        $changes->apply($down['change_id']);

        self::assertSame(8192, (int) (($repo->find($service) ?? throw new \RuntimeException())->config('memory_mb')), 'The memory stays.');
        self::assertSame('failed', $this->db->fetchValue('SELECT status FROM nx_service_changes WHERE id = ?', [$down['change_id']]));
        self::assertSame([], $this->http->requests('PATCH', '/api/application/servers/\d+/build'), 'Nothing is sent to the panel.');
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.change_failed' AND target_id = ?", [$down['change_id']]));

        // While a software change runs, a queued package change waits.
        $this->db->run("UPDATE nx_service_changes SET status = 'queued', error = NULL WHERE id = ?", [$down['change_id']]);
        $this->db->insert('nx_game_software_changes', ['service_id' => $service, 'to_variant_id' => $this->variants['Paper'], 'to_name' => 'Paper', 'status' => 'reinstalling', 'created_at' => '2026-11-30 12:00:00', 'updated_at' => '2026-11-30 12:00:00']);
        $this->expectException(\Nebrix\Provisioning\RetryLaterException::class);
        $changes->apply($down['change_id']);
    }

    public function testOpenPackageChangesAndSoftwareChangesBlockEachOther(): void
    {
        $this->setUpCatalog();
        $this->db->run("UPDATE nx_products SET upgrade_group = 'minecraft' WHERE game_id = ?", [$this->game]);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->order('mc-8', ['server_software' => (string) $this->variants['Vanilla']]);
        $service = $this->fulfil((int) $this->db->fetchValue('SELECT MAX(id) FROM nx_orders'));
        $repo = $this->app->container()->get(ServiceRepository::class);
        $changes = $this->app->container()->get(\Nebrix\Service\ServiceChangeService::class);
        $software = $this->app->container()->get(\Nebrix\Game\SoftwareChangeService::class);

        // A downgrade scheduled for the end of the term blocks a software change (Forge would end with 4 GB).
        $down = $changes->request($repo->find($service) ?? throw new \RuntimeException(), $customer, $this->products['mc-4'], $customer->id, '127.0.0.1');
        self::assertSame('scheduled', $down['status']);
        self::assertSame('A package change of this server is still open. Please wait until it has been applied or take it back first.', $software->blocker($repo->find($service) ?? throw new \RuntimeException()));
        $this->post('/services/' . $service . '/software', ['variant' => (string) $this->variants['Forge'], 'confirm' => '1']);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_game_software_changes'));
        // Pending payment as well.
        $this->db->run("UPDATE nx_service_changes SET status = 'pending_payment' WHERE id = ?", [$down['change_id']]);
        self::assertNotNull($software->blocker($repo->find($service) ?? throw new \RuntimeException()));

        // The other order: a queued software change blocks package change requests.
        $this->db->run("UPDATE nx_service_changes SET status = 'scheduled' WHERE id = ?", [$down['change_id']]);
        $changes->withdraw($repo->find($service) ?? throw new \RuntimeException(), $customer->id, '127.0.0.1');
        self::assertNull($software->blocker($repo->find($service) ?? throw new \RuntimeException()));
        $this->post('/services/' . $service . '/software', ['variant' => (string) $this->variants['Forge'], 'confirm' => '1']);
        self::assertSame('queued', $this->db->fetchValue('SELECT status FROM nx_game_software_changes'));
        $options = $changes->options($repo->find($service) ?? throw new \RuntimeException(), $customer);
        self::assertSame('The server software is being changed. Please wait until it has finished.', $options['blocker']);
        self::assertSame([], $options['targets']);
        try {
            $changes->request($repo->find($service) ?? throw new \RuntimeException(), $customer, $this->products['mc-4'], $customer->id, '127.0.0.1');
            self::fail('Refused while the software changes.');
        } catch (\Nebrix\Service\ServiceChangeException $exception) {
            self::assertSame('The server software is being changed. Please wait until it has finished.', $exception->getMessage());
        }
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_service_changes WHERE status IN ('scheduled', 'pending_payment', 'queued')"));
    }

    public function testTheCachedCatalogFollowsVariantChanges(): void
    {
        $this->setUpCatalog();
        $cache = $this->app->container()->get(CatalogCache::class);
        self::assertStringContainsString('>Paper<', self::softwareSelect($this->get('/products/gameserver/minecraft')->body(), $this->products['mc-8']));
        $before = $cache->fingerprint();

        $this->db->run("UPDATE nx_game_variants SET name = 'PaperMC' WHERE id = ?", [$this->variants['Paper']]);
        self::assertNotSame($before, $cache->fingerprint());
        $eight = self::softwareSelect($this->get('/products/gameserver/minecraft')->body(), $this->products['mc-8']);
        self::assertStringContainsString('>PaperMC<', $eight);

        $this->db->run('UPDATE nx_game_variants SET active = 0 WHERE id = ?', [$this->variants['Forge']]);
        self::assertStringNotContainsString('Forge', self::softwareSelect($this->get('/products/gameserver/minecraft')->body(), $this->products['mc-8']));
    }

    private function fulfil(int $orderId): int
    {
        $invoice = $this->db->fetchOne('SELECT id, total FROM nx_invoices WHERE order_id = ?', [$orderId]) ?? [];
        $this->app->container()->get(PaymentService::class)->recordPayment('manual', 'bank-' . $orderId, (int) $invoice['id'], (int) $invoice['total'], 'EUR');
        $provisioning = $this->app->container()->get(ProvisioningService::class);
        $provisioning->fulfilOrder($orderId);
        $service = (int) $this->db->fetchValue('SELECT s.id FROM nx_services s JOIN nx_order_items oi ON oi.id = s.order_item_id WHERE oi.order_id = ?', [$orderId]);
        $provisioning->provision($service);

        return $service;
    }

    /**
     * @return array<string, mixed>
     */
    private function lastServerRequest(): array
    {
        $requests = $this->http->requests('POST', '/api/application/servers');

        return FakeHttp::json($requests[count($requests) - 1]);
    }
}
