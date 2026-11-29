<?php

declare(strict_types=1);

namespace Nebrix\Tests\Integration\Integrations;

use GuzzleHttp\Psr7\Response;
use Nebrix\Billing\OrderService;
use Nebrix\Game\GameRepository;
use Nebrix\Payment\PaymentService;
use Nebrix\Provisioning\ProvisioningService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Tests\Support\FakeHttp;

/**
 * Game catalog and Pterodactyl (fake panel, tested against a mock only):
 * the order keeps the game, the service is created with it, and the
 * server is created with the game's egg, Docker image and environment
 * unless the product sets its own (a product with its own egg gets none of
 * the game's values) – on Pterodactyl 1.x (nests) and 2.x.
 */
final class GameProvisioningTest extends IntegrationTestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $servers = [];

    private function panel(string $version): int
    {
        $id = $this->createIntegration('pterodactyl', ['base_url' => 'https://203.0.113.20', 'verify_tls' => true, 'api_version' => $version], ['application_api_key' => 'ptla_' . str_repeat('a', 40)]);
        $notFound = new Response(404, [], (string) json_encode(['errors' => [['code' => 'NotFoundHttpException', 'detail' => 'Not found.']]]));
        $egg = static fn (string $image, array $variables): array => ['object' => 'egg', 'attributes' => [
            'docker_image' => $image,
            'docker_images' => ['Default' => $image],
            'startup' => './start.sh',
            'relationships' => ['variables' => ['data' => array_map(static fn (string $name, string $value): array => ['attributes' => ['env_variable' => $name, 'default_value' => $value]], array_keys($variables), $variables)]],
        ]];
        $this->http
            ->on('GET', '/api/application/users/external/(?<ext>[^/]+)', static fn (): Response => $notFound)
            ->on('POST', '/api/application/users', ['attributes' => ['id' => 77, 'username' => 'nx1', 'email' => 'x@example.test']], 201)
            ->on('GET', '/api/application/servers/external/(?<ext>[^/]+)', fn ($r, array $m): Response => isset($this->servers[$m['ext']])
                ? new Response(200, [], (string) json_encode(['attributes' => $this->servers[$m['ext']]])) : $notFound)
            ->on('POST', '/api/application/servers', function ($request): Response {
                $data = FakeHttp::json($request);
                $this->servers[$data['external_id']] = ['id' => 900 + count($this->servers), 'identifier' => 'abcd1234', 'uuid' => 'abcd1234-0000-0000-0000-000000000000'];

                return new Response(201, [], (string) json_encode(['attributes' => $this->servers[$data['external_id']]]));
            })
            // Rust: nest 3 / egg 12 (1.x) or egg 12 (2.x); Minecraft egg 5 for the product override.
            ->on('GET', '/api/application/nests/3/eggs/12', $egg('ghcr.io/parkervcp/games:rust', ['MAX_PLAYERS' => '50', 'WORLD_SIZE' => '3000']))
            ->on('GET', '/api/application/eggs/12', $egg('ghcr.io/parkervcp/games:rust', ['MAX_PLAYERS' => '50', 'WORLD_SIZE' => '3000']))
            ->on('GET', '/api/application/nests/1/eggs/5', $egg('ghcr.io/pterodactyl/yolks:java_21', ['SERVER_JARFILE' => 'server.jar']))
            ->on('GET', '/api/application/eggs/5', $egg('ghcr.io/pterodactyl/yolks:java_21', ['SERVER_JARFILE' => 'server.jar']));

        return $id;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function rustProduct(int $integrationId, int $gameId, array $config = []): int
    {
        return $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'minecraft', 'name' => 'Rust Basic', 'slug' => 'rust-basic-' . random_int(1, 99999), 'price' => 1299, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 1, 'integration_id' => $integrationId, 'game_id' => $gameId,
            'provisioning_config' => $config + ['location_id' => 2, 'memory_mb' => 8192, 'swap_mb' => 0, 'disk_mb' => 20480, 'cpu_percent' => 200, 'io' => 500, 'databases' => 0, 'allocations' => 1, 'backups' => 2,
                'environment' => '{"MAX_PLAYERS": "100"}'],
        ]);
    }

    private function rust(): int
    {
        return $this->app->container()->get(GameRepository::class)->save(null, [
            'name' => 'Rust', 'slug' => 'rust', 'is_active' => 1, 'sort_order' => 0, 'nest_id' => 3, 'egg_id' => 12,
            'docker_image' => 'ghcr.io/parkervcp/games:rust-staging', 'environment' => '{"MAX_PLAYERS": "60", "SERVER_IDENTITY": "nebrix"}',
        ]);
    }

    /**
     * Orders the product, records the payment, fulfils the order and provisions the service.
     *
     * @return array{service_id: int, request: array<string, mixed>}
     */
    private function orderAndProvision(int $productId): array
    {
        $customer = $this->createUser();
        $result = $this->app->container()->get(OrderService::class)->place($customer, $productId, ['server_name' => 'Wipe Day'], '127.0.0.1');
        $total = (int) $this->db->fetchValue('SELECT total FROM nx_invoices WHERE id = ?', [$result['invoice_id']]);
        $this->app->container()->get(PaymentService::class)->recordPayment('manual', 'bank-' . $result['order_id'], (int) $result['invoice_id'], $total, 'EUR');
        $provisioning = $this->app->container()->get(ProvisioningService::class);
        $provisioning->fulfilOrder((int) $result['order_id']);
        $serviceId = (int) $this->db->fetchValue('SELECT s.id FROM nx_services s JOIN nx_order_items oi ON oi.id = s.order_item_id WHERE oi.order_id = ?', [$result['order_id']]);
        $provisioning->provision($serviceId);
        $requests = $this->http->requests('POST', '/api/application/servers');

        return ['service_id' => $serviceId, 'request' => FakeHttp::json($requests[count($requests) - 1])];
    }

    public function testPterodactylOneUsesTheNestAndEggOfTheGame(): void
    {
        $integration = $this->panel('1');
        $game = $this->rust();
        $product = $this->rustProduct($integration, $game);

        $result = $this->orderAndProvision($product);

        self::assertSame(12, $result['request']['egg']);
        self::assertCount(1, $this->http->requests('GET', '/api/application/nests/3/eggs/12'));
        self::assertSame('ghcr.io/parkervcp/games:rust-staging', $result['request']['docker_image'], 'The image of the game replaces the egg default.');
        // Egg defaults < game < product.
        self::assertSame(['MAX_PLAYERS' => '100', 'WORLD_SIZE' => '3000', 'SERVER_IDENTITY' => 'nebrix'], $result['request']['environment']);
        self::assertSame(8192, $result['request']['limits']['memory']);
        // The service keeps the game as ordered.
        $service = $this->db->fetchOne('SELECT game_id, game_name, status FROM nx_services WHERE id = ?', [$result['service_id']]);
        self::assertSame(['game_id' => $game, 'game_name' => 'Rust', 'status' => 'active'], $service);
    }

    public function testPterodactylTwoUsesTheEggOfTheGameWithoutNests(): void
    {
        $integration = $this->panel('2');
        $product = $this->rustProduct($integration, $this->rust());

        $result = $this->orderAndProvision($product);

        self::assertSame(12, $result['request']['egg']);
        self::assertCount(1, $this->http->requests('GET', '/api/application/eggs/12'));
        self::assertSame([], $this->http->requests('GET', '/api/application/nests/3/eggs/12'));
    }

    public function testTheProductOverridesTheEggAndImageOfTheGame(): void
    {
        $integration = $this->panel('1');
        $product = $this->rustProduct($integration, $this->rust(), ['nest_id' => 1, 'egg_id' => 5, 'docker_image' => 'ghcr.io/pterodactyl/yolks:java_17', 'environment' => '{"SERVER_JARFILE": "paper.jar"}']);

        $result = $this->orderAndProvision($product);

        self::assertSame(5, $result['request']['egg']);
        self::assertSame([], $this->http->requests('GET', '/api/application/nests/3/eggs/12'), 'The egg of the game is not read.');
        self::assertSame('ghcr.io/pterodactyl/yolks:java_17', $result['request']['docker_image']);
        // The game's variables belong to the game's egg: with another egg only the egg defaults and the product's values apply.
        self::assertSame(['SERVER_JARFILE' => 'paper.jar'], $result['request']['environment']);

        // Own egg without own image and variables: the egg's defaults – never the game's image (another egg's image).
        $plain = $this->rustProduct($integration, $this->app->container()->get(GameRepository::class)->save(null, [
            'name' => 'Rust 2', 'slug' => 'rust-2', 'is_active' => 1, 'sort_order' => 1, 'nest_id' => 3, 'egg_id' => 12,
            'docker_image' => 'ghcr.io/parkervcp/games:rust-staging', 'environment' => '{"MAX_PLAYERS": "60"}',
        ]), ['nest_id' => 1, 'egg_id' => 5, 'docker_image' => '', 'environment' => '']);
        $result = $this->orderAndProvision($plain);
        self::assertSame(5, $result['request']['egg']);
        self::assertSame('ghcr.io/pterodactyl/yolks:java_21', $result['request']['docker_image']);
        self::assertSame(['SERVER_JARFILE' => 'server.jar'], $result['request']['environment']);
    }

    public function testAChangedGameAppliesToServersSetUpLaterButKeepsTheOrderedName(): void
    {
        $integration = $this->panel('2');
        $game = $this->rust();
        $product = $this->rustProduct($integration, $game);
        $customer = $this->createUser();
        $result = $this->app->container()->get(OrderService::class)->place($customer, $product, ['server_name' => 'Wipe Day'], '127.0.0.1');
        self::assertSame(['game_id' => $game, 'game_name' => 'Rust'], $this->db->fetchOne('SELECT game_id, game_name FROM nx_order_items WHERE order_id = ?', [$result['order_id']]));

        // Renamed and moved to another egg before the server was set up: the server uses the
        // current mapping (e.g. a corrected egg), the order and the service keep the ordered name.
        $this->app->container()->get(GameRepository::class)->save($game, ['name' => 'Rust (Staging)', 'egg_id' => 5, 'nest_id' => null, 'docker_image' => null, 'environment' => null]);
        $total = (int) $this->db->fetchValue('SELECT total FROM nx_invoices WHERE id = ?', [$result['invoice_id']]);
        $this->app->container()->get(PaymentService::class)->recordPayment('manual', 'bank-renamed', (int) $result['invoice_id'], $total, 'EUR');
        $provisioning = $this->app->container()->get(ProvisioningService::class);
        $provisioning->fulfilOrder((int) $result['order_id']);
        $serviceId = (int) $this->db->fetchValue('SELECT s.id FROM nx_services s JOIN nx_order_items oi ON oi.id = s.order_item_id WHERE oi.order_id = ?', [$result['order_id']]);
        $provisioning->provision($serviceId);

        self::assertSame(5, FakeHttp::json($this->http->requests('POST', '/api/application/servers')[0])['egg']);
        self::assertSame('Rust', $this->db->fetchValue('SELECT game_name FROM nx_services WHERE id = ?', [$serviceId]));
    }

    public function testWithoutAnEggProvisioningFailsBeforeAnyServerIsCreated(): void
    {
        $integration = $this->panel('2');
        $game = $this->app->container()->get(GameRepository::class)->save(null, ['name' => 'Valheim', 'slug' => 'valheim', 'is_active' => 1, 'sort_order' => 0]);
        $owner = $this->createUser();
        $service = $this->createService($owner, 'minecraft', $integration, ['location_id' => 2, 'memory_mb' => 1024, 'disk_mb' => 1024, '_options' => ['server_name' => 'V']]);
        $this->db->update('nx_services', ['game_id' => $game, 'game_name' => 'Valheim'], ['id' => $service->id]);

        try {
            $this->app->container()->get(\Nebrix\Provisioning\PterodactylProvisioner::class)->provision($this->reload($service->id), $owner);
            self::fail('Provisioned without an egg.');
        } catch (\Nebrix\Integration\IntegrationException $exception) {
            self::assertStringContainsString('egg', $exception->getMessage());
        }
        self::assertSame([], $this->http->requests('POST', '/api/application/servers'));
    }
}
