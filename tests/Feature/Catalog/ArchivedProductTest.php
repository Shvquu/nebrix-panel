<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use Nebrix\Api\ApiTokenService;
use Nebrix\Auth\Role;
use Nebrix\Billing\InvoiceService;
use Nebrix\Billing\OrderException;
use Nebrix\Billing\OrderService;
use Nebrix\Cache\CacheStore;
use Nebrix\Catalog\ProductRemoval;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Repository\ProductRepository;
use Nebrix\Service\ServiceChangeException;
use Nebrix\Service\ServiceChangeService;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Website\CatalogCache;

/**
 * Archived products: never orderable again (website, store, cart and
 * checkout, order transaction, REST API, package change targets) – even
 * when is_active is set again by hand – while their services keep running,
 * renewing and can change to other packages; the website catalog cache
 * shows a deletion or archiving at once.
 */
final class ArchivedProductTest extends FeatureTestCase
{
    use CatalogFixtures;

    public function testAnArchivedProductCannotBeOrderedAnywhere(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('api.enabled', true);
        $orders = $this->app->container()->get(OrderService::class);
        $archived = $this->product('TS Retired', 500, ['upgrade_group' => 'ts']);
        $other = $this->product('TS Current', 900, ['upgrade_group' => 'ts']);
        $slug = (string) $this->db->fetchValue('SELECT slug FROM nx_products WHERE id = ?', [$archived]);
        $customer = $this->createUser();
        $this->cartItem($customer, $archived);
        $this->service($this->createUser(), $archived);
        // A customer on the other package of the group (target of package changes).
        $owner = $this->createUser();
        $neighbour = $this->service($owner, $other);
        // An order line checked before the product was archived (the transaction checks again).
        $line = $orders->prepareLine($customer, $orders->orderable($customer, $archived), ['server_name' => 'Team'], null);

        self::assertSame(ProductRemoval::ARCHIVED, $this->app->container()->get(ProductRemoval::class)->remove($archived)['result']);
        // Someone sets the product active again by hand: the archive still holds.
        $this->db->update('nx_products', ['is_active' => 1], ['id' => $archived]);

        // Website and dashboard lists.
        $website = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('TS Current', $website);
        self::assertStringNotContainsString('TS Retired', $website);
        $products = $this->app->container()->get(ProductRepository::class);
        self::assertNotContains($archived, array_map(static fn (array $p): int => (int) $p['id'], $products->orderable(null)));
        self::assertNotContains($archived, array_map(static fn (array $p): int => (int) $p['id'], $products->publicListing()));

        // Store: neither the order page nor the order.
        $this->actingAs($customer);
        self::assertSame(404, $this->get('/store/' . $slug)->status());
        self::assertSame(404, $this->post('/store/' . $slug, ['accept_terms' => '1', 'start_immediately' => '1', 'server_name' => 'Team'])->status());
        $store = $this->get('/store', ['category' => 'teamspeak'])->body();
        self::assertStringContainsString('TS Current', $store);
        self::assertStringNotContainsString('TS Retired', $store);
        // Order service (store, cart, API) and the order transaction itself.
        try {
            $orders->place($customer, $archived, ['server_name' => 'Team'], '127.0.0.1');
            self::fail('An archived product was ordered.');
        } catch (OrderException $exception) {
            self::assertSame('This product is not available.', $exception->getMessage());
        }
        try {
            (new \ReflectionMethod(OrderService::class, 'submit'))->invoke($orders, $customer, [$line], '127.0.0.1', null);
            self::fail('The order transaction accepted an archived product.');
        } catch (OrderException $exception) {
            self::assertSame('This product is not available.', $exception->getMessage());
        }
        // Cart: not added again; the old item is shown as unavailable and blocks the checkout.
        $this->post('/cart/items', ['product_id' => (string) $archived, 'server_name' => 'Team']);
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM nx_cart_items'));
        $cart = $this->get('/cart')->body();
        self::assertStringContainsString('This product is not available.', $cart);
        $this->post('/cart/checkout', ['accept_terms' => '1', 'start_immediately' => '1', 'total' => '595']);
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_orders WHERE user_id = ?', [$customer->id]));

        // REST API: not listed, not shown, not orderable.
        $token = $this->app->container()->get(ApiTokenService::class)->create($customer, 'Test', ['products:read', 'orders:create'], 30, [], '127.0.0.1')['secret'];
        $api = fn (string $method, string $uri, ?array $json = null): Response => $this->app->handle(Request::create($method, $uri, [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token] + ($json !== null ? ['CONTENT_TYPE' => 'application/json'] : []), $json !== null ? (string) json_encode($json) : ''));
        $listed = array_column((array) (json_decode($api('GET', '/api/v1/products?per_page=100')->body(), true)['data'] ?? []), 'id');
        self::assertContains($other, $listed);
        self::assertNotContains($archived, $listed);
        self::assertSame(404, $api('GET', '/api/v1/products/' . $archived)->status());
        self::assertSame(404, $api('POST', '/api/v1/orders', ['product_id' => $archived, 'accept_terms' => true, 'options' => ['server_name' => 'Team']])->status());
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_orders WHERE user_id = ?', [$customer->id]));

        // Package changes: no service switches to it, not even by staff.
        $changes = $this->app->container()->get(ServiceChangeService::class);
        $service = $this->app->container()->get(ServiceRepository::class)->find($neighbour) ?? throw new \RuntimeException('missing');
        self::assertNotContains('TS Retired', array_map(static fn (array $t): string => (string) $t['product']['name'], $changes->adminTargets($service, $owner)));
        self::assertNotContains('TS Retired', array_map(static fn (array $t): string => (string) $t['product']['name'], $changes->options($service, $owner)['targets']));
        try {
            $changes->request($service, $owner, $archived, null, '127.0.0.1', true, true);
            self::fail('Changed to an archived package.');
        } catch (ServiceChangeException $exception) {
            self::assertSame('This package is not available for your service.', $exception->getMessage());
        }
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_service_changes'));
    }

    public function testServicesOfAnArchivedProductKeepRunningRenewingAndCanChangeAway(): void
    {
        $archived = $this->product('TS Legacy Plan', 500, ['upgrade_group' => 'ts']);
        $this->product('TS New Plan', 900, ['upgrade_group' => 'ts']);
        $owner = $this->createUser();
        $serviceId = $this->service($owner, $archived);
        self::assertSame(ProductRemoval::ARCHIVED, $this->app->container()->get(ProductRemoval::class)->remove($archived)['result']);
        $services = $this->app->container()->get(ServiceRepository::class);
        $service = $services->find($serviceId) ?? throw new \RuntimeException('missing');

        // Renewal at the agreed price.
        $invoiceId = $this->app->container()->get(InvoiceService::class)->createRenewal($service);
        self::assertNotNull($invoiceId);
        self::assertSame(500, (int) $this->db->fetchValue('SELECT unit_amount FROM nx_invoice_items WHERE invoice_id = ?', [$invoiceId]));
        $this->db->run('DELETE FROM nx_invoice_items WHERE invoice_id = ?', [$invoiceId]);
        $this->db->run('DELETE FROM nx_invoices WHERE id = ?', [$invoiceId]);

        // The group's other package is offered and the change is accepted.
        $changes = $this->app->container()->get(ServiceChangeService::class);
        self::assertSame(['TS New Plan'], array_map(static fn (array $t): string => (string) $t['product']['name'], $changes->adminTargets($service, $owner)));
        $newPlan = (int) $this->db->fetchValue("SELECT id FROM nx_products WHERE name = 'TS New Plan'");
        $changes->request($service, $owner, $newPlan, null, '127.0.0.1', true, true);
        self::assertSame(['from_product_id' => $archived, 'to_product_id' => $newPlan], array_map('intval', $this->db->fetchOne('SELECT from_product_id, to_product_id FROM nx_service_changes WHERE service_id = ?', [$serviceId]) ?? []));

        // The administration still shows the product of the service.
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('TS Legacy Plan', $this->get('/admin/customers/' . $owner->id)->body());
    }

    public function testTheWebsiteShowsADeletionOrArchivingAtOnce(): void
    {
        $gone = $this->product('TS Vanishing');
        $used = $this->product('TS Archiving');
        $this->product('TS Staying');
        $this->service($this->createUser(), $used);
        $page = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('TS Vanishing', $page);
        self::assertStringContainsString('TS Archiving', $page);
        self::assertNotNull($this->app->container()->get(CacheStore::class)->get(CatalogCache::KEY), 'The catalog is cached.');

        $this->actingAs($this->createUser(Role::ADMIN));
        $this->post('/admin/products/' . $gone . '/delete', ['expected' => 'delete']);
        self::assertNull($this->app->container()->get(CacheStore::class)->get(CatalogCache::KEY), 'The deletion drops the cached catalog.');
        $this->post('/admin/products/' . $used . '/delete', ['expected' => 'archive']);
        $this->cookies = [];
        $page = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('TS Staying', $page);
        self::assertStringNotContainsString('TS Vanishing', $page);
        self::assertStringNotContainsString('TS Archiving', $page);
    }
}
