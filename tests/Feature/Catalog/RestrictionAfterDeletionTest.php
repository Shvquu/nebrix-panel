<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use Nebrix\Auth\Role;
use Nebrix\Billing\Coupons\CouponException;
use Nebrix\Billing\Coupons\CouponService;
use Nebrix\Billing\OrderService;
use Nebrix\Billing\Sales\SaleService;
use Nebrix\Core\Config;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Provisioning\ProvisioningService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\Addon\AddonRepository;
use Nebrix\Service\ServiceChangeService;
use Nebrix\Service\ServiceRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Psr\Http\Client\ClientInterface;

/**
 * A deletion never widens a restriction: a coupon, sale or add-on whose
 * last product is deleted stays restricted to no product – a permanent
 * coupon of an existing service does not start to apply to the packages it
 * changes to, and nothing matches even when such an entry is activated
 * again by hand (regression of the catalog review, finding 1).
 */
final class RestrictionAfterDeletionTest extends FeatureTestCase
{
    use CatalogFixtures;

    private FakeHttp $http;
    private int $integration;

    /** @var array<string, string> */
    private array $guest = ['rootfs' => 'local-lvm:vm-20001-disk-0,size=10G', 'net0' => 'name=eth0,bridge=vmbr0,hwaddr=BC:24:11:00:00:01,ip=dhcp', 'cores' => '1', 'memory' => '1024'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-07-01 00:00:00'));
        $this->http = new FakeHttp();
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager(
            $c->get(IntegrationRepository::class),
            $c->get(ClientInterface::class),
            $c->get(UrlGuard::class),
            $c->get(IntegrationLogger::class),
            $c->get(Config::class),
        ));
        $this->integration = $container->get(IntegrationRepository::class)->create('proxmox', 'Cluster', true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'nebrix@pve!panel', 'verify_tls' => true], ['token_secret' => '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0']);
        $json = static fn (mixed $data): Response => new Response(200, [], json_encode(['data' => $data], JSON_THROW_ON_ERROR));
        $this->http->on('GET', '/api2/json/nodes/pve1/lxc/20001/config', fn (): Response => $json($this->guest));
    }

    /**
     * @param array<string, mixed> $resources
     */
    private function lxc(string $name, int $price, array $resources, ?string $group = 'lxc-fsn'): int
    {
        return $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'lxc', 'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)) . '-' . random_int(1, 99999), 'price' => $price, 'setup_fee' => 0,
            'currency' => 'EUR', 'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 1,
            'integration_id' => $this->integration, 'upgrade_group' => $group,
            'provisioning_config' => $resources + ['ostemplate' => 'local:vztmpl/debian-12.tar.zst', 'storage' => 'local-lvm', 'bridge' => 'vmbr0', 'rate_mbps' => 0, 'unprivileged' => true, 'vmid_start' => 20000],
        ]);
    }

    public function testDeletingTheLastProductOfAForeverCouponDoesNotWidenItForExistingServices(): void
    {
        $small = $this->lxc('LXC S', 1000, ['cores' => 1, 'memory_mb' => 1024, 'swap_mb' => 512, 'disk_gb' => 10]);
        $large = $this->lxc('LXC XL', 4000, ['cores' => 8, 'memory_mb' => 8192, 'swap_mb' => 512, 'disk_gb' => 80]);
        $promo = $this->lxc('LXC Promo', 500, ['cores' => 1, 'memory_mb' => 512, 'swap_mb' => 512, 'disk_gb' => 5], null);
        $admin = $this->createUser(Role::ADMIN);
        $coupons = $this->app->container()->get(CouponService::class);
        $couponId = $coupons->save(null, ['code' => 'HALFS', 'type' => 'percent', 'value' => 5000, 'duration' => 'forever', 'product_ids' => [$small], 'max_uses_per_customer' => 1, 'is_active' => true], $admin->id);
        $customer = $this->createUser();
        $result = $this->app->container()->get(OrderService::class)->place($customer, $small, ['hostname' => 'web01'], '127.0.0.1', 'HALFS');
        $this->db->update('nx_orders', ['status' => 'paid'], ['id' => $result['order_id']]);
        $this->app->container()->get(ProvisioningService::class)->fulfilOrder($result['order_id']);
        $serviceId = (int) $this->db->fetchValue('SELECT s.`id` FROM `nx_services` s JOIN `nx_order_items` i ON i.`id` = s.`order_item_id` WHERE i.`order_id` = ?', [$result['order_id']]);
        $this->db->update('nx_services', ['status' => 'active', 'next_due_at' => '2026-07-16 00:00:00'], ['id' => $serviceId]);
        $this->app->container()->get(ServiceRepository::class)->mergeRemote($serviceId, ['node' => 'pve1', 'vmid' => 20001, 'type' => 'lxc', 'step' => 'done']);
        $this->guest['description'] = 'nebrix-service-' . $serviceId;

        // Later the coupon is moved to a new promo product only (never ordered).
        $this->db->update('nx_coupons', ['product_ids' => (string) $promo], ['id' => $couponId]);
        $prices = function () use ($serviceId, $customer): array {
            $service = $this->app->container()->get(ServiceRepository::class)->find($serviceId) ?? throw new \RuntimeException('missing');

            return array_map(static fn (array $t): array => [(int) $t['product']['id'], (int) $t['recurring']], $this->app->container()->get(ServiceChangeService::class)->options($service, $customer)['targets']);
        };
        $before = $prices();
        self::assertSame([[$large, 4000]], $before, 'Without its product the coupon does not apply to the change.');

        $this->actingAs($admin);
        $this->post('/admin/products/' . $promo . '/delete', ['expected' => 'delete']);
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$promo]));
        // Restricted to no product (never NULL = "all products") and inactive.
        self::assertSame(['product_ids' => CouponService::NO_PRODUCTS, 'is_active' => 0], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$couponId]));
        self::assertSame($before, $prices(), 'Deleting the promo product did not change the permanent coupon of the service.');

        // Activated again by hand: still valid for no product.
        $this->db->update('nx_coupons', ['is_active' => 1], ['id' => $couponId]);
        $product = $this->app->container()->get(ProductRepository::class)->find($large) ?? [];
        try {
            $coupons->evaluate('HALFS', $product, $this->createUser(), 4000, 0);
            self::fail('A coupon whose products were deleted applied to another product.');
        } catch (CouponException $exception) {
            self::assertSame('This coupon code is not valid for this product.', $exception->getMessage());
        }
        self::assertSame($before, $prices());
    }

    public function testSalesAndAddOnsLeftWithoutProductsMatchNothing(): void
    {
        $gone = $this->product('TS Gone');
        $other = $this->product('TS Other');
        $sale = $this->sale('Gone sale', [$gone]);
        $addon = $this->addon('Gone add-on', [$gone]);
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->post('/admin/products/' . $gone . '/delete', ['expected' => 'delete']);

        // Activated again by hand: they still apply to no product.
        $this->db->update('nx_sales', ['is_active' => 1], ['id' => $sale]);
        $this->db->update('nx_addons', ['is_active' => 1], ['id' => $addon]);
        $product = $this->app->container()->get(ProductRepository::class)->find($other) ?? [];
        $running = $this->app->container()->get(SaleService::class)->running();
        self::assertContains($sale, array_map(static fn (array $s): int => (int) $s['id'], $running));
        self::assertNull(SaleService::bestFor($running, $product), 'A sale of selected products without products applies to none.');
        $addonRow = $this->app->container()->get(AddonRepository::class)->find($addon) ?? [];
        self::assertFalse(AddonRepository::offers($addonRow, $product), 'An add-on without products and categories is offered for none.');
    }
}
