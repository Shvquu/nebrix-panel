<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Performance;

use DateTimeImmutable;
use Nebrix\Auth\Role;
use Nebrix\Billing\Sales\SaleService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\CountsQueries;
use Nebrix\Website\CatalogCache;

/**
 * Query-count regression tests of the hot pages: the number of SQL
 * statements must not grow with the number of products, services or
 * invoices (no N+1), and stays within a fixed budget.
 */
final class QueryCountTest extends FeatureTestCase
{
    use CountsQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-07-01 12:00:00'));
        // A running sale and promotions: the previous prices (§ 11 PAngV) were one query per product and cycle.
        $this->app->container()->get(SaleService::class)->save(null, [
            'name' => 'Summer', 'banner_text' => null, 'discount_bp' => 1000, 'permanent' => true, 'scope' => 'categories', 'categories' => ['lxc'], 'product_ids' => [],
            'starts_at' => '2026-06-01 00:00:00', 'ends_at' => '2026-08-01 00:00:00', 'show_banner' => true, 'is_active' => true,
        ], 1);
    }

    private function addProducts(int $count): void
    {
        $products = $this->app->container()->get(ProductRepository::class);
        for ($i = 0; $i < $count; $i++) {
            $products->create([
                'category' => $i % 2 === 0 ? 'lxc' : 'teamspeak', 'name' => 'P' . $i . '-' . random_int(1, 99999), 'slug' => 'p-' . random_int(1, 9999999), 'price' => 500 + $i, 'setup_fee' => 0,
                'currency' => 'EUR', 'billing_cycle' => 'monthly', 'billing_cycles' => ['quarterly' => 300, 'annually' => 1000], 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1,
                'auto_provision' => 0, 'promo_bp' => $i % 3 === 0 ? 1500 : null, 'promo_starts_at' => '2026-06-15 00:00:00', 'promo_ends_at' => '2026-07-15 00:00:00',
                'provisioning_config' => $i % 2 === 0 ? ['cores' => 1, 'memory_mb' => 1024, 'disk_gb' => 10] : ['slots' => 10],
            ]);
        }
    }

    private function addServices(int $userId, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->db->insert('nx_services', ['user_id' => $userId, 'category' => 'teamspeak', 'name' => 'TS ' . $i, 'status' => 'active', 'billing_cycle' => 'monthly', 'recurring_amount' => 300,
                'currency' => 'EUR', 'next_due_at' => '2026-08-01 00:00:00', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
            $this->db->insert('nx_invoices', ['number' => 'QC-' . $userId . '-' . bin2hex(random_bytes(4)), 'user_id' => $userId, 'type' => 'renewal', 'status' => 'unpaid', 'currency' => 'EUR', 'subtotal' => 300, 'tax' => 57,
                'total' => 357, 'due_at' => '2026-07-10 00:00:00', 'created_at' => '2026-07-01 00:00:00', 'updated_at' => '2026-07-01 00:00:00']);
        }
    }

    /**
     * Statements of one page view (after a warm-up view: the test process
     * keeps services such as the settings between requests, production
     * processes do not); $rebuild drops the catalog cache before.
     */
    private function statements(string $path, bool $rebuild = false): int
    {
        $this->get($path);
        if ($rebuild) {
            $this->app->container()->get(CatalogCache::class)->forget();
        }
        [$response, $queries] = $this->recordQueries(fn () => $this->get($path));
        self::assertSame(200, $response->status(), $path);

        return count($queries);
    }

    public function testWebsitePagesDoNotQueryPerProduct(): void
    {
        $this->addProducts(4);
        $few = $this->statements('/products/vserver', true);
        $this->addProducts(12);
        self::assertSame($few, $this->statements('/products/vserver', true), 'Building the catalog: the same number of statements for 4 and 16 products.');
        self::assertLessThanOrEqual(12, $few);

        // From the cache: settings, fingerprint, cache entry.
        foreach (['/', '/products', '/products/vserver', '/products/teamspeak'] as $path) {
            self::assertLessThanOrEqual(4, $this->statements($path), $path);
        }
    }

    public function testStoreDoesNotQueryPerProduct(): void
    {
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->addProducts(4);
        $few = $this->statements('/store');
        $this->addProducts(12);
        self::assertSame($few, $this->statements('/store'), 'The running sales are read once, not per product.');
        self::assertLessThanOrEqual(12, $few);
    }

    public function testCustomerDashboardAndServiceListDoNotQueryPerService(): void
    {
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->addServices($customer->id, 2);
        $dashboard = $this->statements('/dashboard');
        $services = $this->statements('/services');
        $this->addServices($customer->id, 10);
        // At most one more statement once widgets show a capped list (no statement per service).
        self::assertLessThanOrEqual($dashboard + 1, $this->statements('/dashboard'));
        self::assertSame($services, $this->statements('/services'));
        // Widgets (onboarding, payments, credit, tickets), notification bell and live state included.
        self::assertLessThanOrEqual(26, $dashboard);
        self::assertLessThanOrEqual(10, $services);
    }

    public function testAdminDashboardStaysWithinItsBudget(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->addServices($this->createUser()->id, 3);
        $budget = $this->statements('/admin');
        $this->addServices($this->createUser()->id, 10);
        self::assertSame($budget, $this->statements('/admin'));
        self::assertLessThanOrEqual(22, $budget);
        // Service list of the administration: one page, one count.
        $list = $this->statements('/admin/services');
        $this->addServices($this->createUser()->id, 10);
        self::assertSame($list, $this->statements('/admin/services'));
    }
}
