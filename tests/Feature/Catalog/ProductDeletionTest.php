<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Repository\ProductRepository;
use Nebrix\Service\Service;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\MarketingTestHelpers;

/**
 * Admin → Products → Delete: the confirmation page, permanent deletion of
 * products that were never used (with every catalog reference cleaned up),
 * archiving of products in use (services, orders, package changes), the
 * race with an order placed between confirmation and execution, restoring,
 * the archive tab, the pickers, permissions, CSRF and the audit log.
 */
final class ProductDeletionTest extends FeatureTestCase
{
    use CatalogFixtures;
    use MarketingTestHelpers;

    private function admin(): User
    {
        $admin = $this->createUser(Role::ADMIN);
        $this->actingAs($admin);

        return $admin;
    }

    public function testAnUnusedProductIsDeletedWithAllItsCatalogReferences(): void
    {
        $product = $this->product('TS Gone', 500, ['upgrade_group' => 'ts', 'website_line' => 'Classic']);
        $other = $this->product('TS Stays', 900, ['upgrade_group' => 'ts', 'website_line' => 'Classic']);
        $this->app->container()->get(ProductRepository::class)->update($product, ['price' => 600]); // second price history entry
        $shared = $this->coupon('SHARED10', [$product, $other]);
        $only = $this->coupon('ONLY10', [$product]);
        $all = $this->coupon('ALL10', []);
        $saleOnly = $this->sale('Only this one', [$product]);
        $saleShared = $this->sale('Both', [$product, $other]);
        $addonOnly = $this->addon('Extra slots', [$product]);
        $addonCategory = $this->addon('Priority', [$product], 'vps');
        $bundleBroken = $this->bundle('Pair', [['product_id' => $product], ['product_id' => $other]]);
        $bundleKept = $this->bundle('Trio', [['product_id' => $product], ['product_id' => $other], ['category' => 'domain']]);
        $template = $this->template('Debian', [$product, $other]);
        $customer = $this->createUser();
        $this->cartItem($customer, $product);
        $this->cartItem($customer, $other);

        $this->admin();
        $page = $this->get('/admin/products/' . $product . '/delete');
        self::assertSame(200, $page->status());
        $html = $page->body();
        self::assertStringContainsString('This product was never used. It can be deleted permanently.', $html);
        self::assertStringContainsString('Delete permanently', $html);
        foreach (['SHARED10', 'ONLY10', 'Only this one', 'Both', 'Extra slots', 'Priority', 'Pair', 'Trio', 'Debian'] as $reference) {
            self::assertStringContainsString($reference, $html);
        }
        self::assertStringNotContainsString('ALL10', $html, 'A coupon for all products does not refer to the product.');
        self::assertStringContainsString('only this product: will be deactivated', $html);
        self::assertSame(2, substr_count($html, 'the product is removed and the bundle deactivated'));

        $response = $this->post('/admin/products/' . $product . '/delete', ['expected' => 'delete']);
        $this->assertRedirect($response, '/admin/products');
        $list = $this->followRedirect($response)->body();
        self::assertStringContainsString('The product &quot;TS Gone&quot; has been deleted.', $list);
        self::assertStringContainsString('Coupon &quot;ONLY10&quot; applied only to this product', $list);

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$product]));
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$other]));
        // Coupons: removed from the list; a coupon only for this product is deactivated (an empty list would mean "all products").
        self::assertSame(['product_ids' => (string) $other, 'is_active' => 1], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$shared]));
        self::assertSame(['product_ids' => \Nebrix\Billing\Coupons\CouponService::NO_PRODUCTS, 'is_active' => 0], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$only]));
        self::assertSame(['product_ids' => null, 'is_active' => 1], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$all]));
        self::assertSame(['product_ids' => null, 'is_active' => 0], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_sales WHERE id = ?', [$saleOnly]));
        self::assertSame(['product_ids' => (string) $other, 'is_active' => 1], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_sales WHERE id = ?', [$saleShared]));
        self::assertSame(['product_ids' => null, 'is_active' => 0], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_addons WHERE id = ?', [$addonOnly]));
        self::assertSame(['product_ids' => null, 'is_active' => 1], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_addons WHERE id = ?', [$addonCategory]), 'Still offered by its category.');
        // Bundles: the component is removed and every bundle that lost one is deactivated (its discount was for the whole set).
        self::assertSame(['components' => '[{"product_id":' . $other . '}]', 'is_active' => 0], $this->db->fetchOne('SELECT components, is_active FROM nx_bundles WHERE id = ?', [$bundleBroken]));
        self::assertSame(['components' => '[{"product_id":' . $other . '},{"category":"domain"}]', 'is_active' => 0], $this->db->fetchOne('SELECT components, is_active FROM nx_bundles WHERE id = ?', [$bundleKept]));
        // Template links, cart items and the price history go with the product; the rest stays.
        self::assertSame([$other], array_map('intval', array_column($this->db->fetchAll('SELECT product_id FROM nx_server_template_products WHERE template_id = ?', [$template]), 'product_id')));
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM nx_cart_items'));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_product_price_history WHERE product_id = ?', [$product]));
        self::assertGreaterThan(0, $this->rows('SELECT COUNT(*) FROM nx_product_price_history WHERE product_id = ?', [$other]));

        $audit = $this->db->fetchOne("SELECT * FROM nx_audit_log WHERE action = 'product.deleted' AND target_id = ?", [$product]);
        self::assertNotNull($audit);
        $details = json_decode((string) $audit['details'], true);
        self::assertSame('TS Gone', $details['name']);
        self::assertSame([$shared, $only], $details['coupons']);
        self::assertSame(['coupons' => [$only], 'sales' => [$saleOnly], 'addons' => [$addonOnly], 'bundles' => [$bundleBroken, $bundleKept]], $details['deactivated']);
        self::assertSame(['templates' => 1, 'cart_items' => 1, 'price_history' => 2], array_intersect_key($details, array_flip(['templates', 'cart_items', 'price_history'])));
    }

    public function testAProductInUseIsArchivedInsteadOfDeleted(): void
    {
        $customer = $this->createUser();
        $owner = $this->createUser();
        $kinds = [
            'terminated service' => function (int $product) use ($owner): void {
                $this->service($owner, $product, Service::STATUS_TERMINATED);
            },
            'pending service' => function (int $product) use ($owner): void {
                $this->service($owner, $product, Service::STATUS_PENDING);
            },
            'cancelled order' => function (int $product) use ($customer): void {
                $order = $this->order($customer, $product);
                $this->db->update('nx_orders', ['status' => 'cancelled'], ['id' => $order['order_id']]);
            },
            'package change to it' => function (int $product) use ($owner): void {
                $from = $this->product('TS From');
                $this->serviceChange($owner, $this->service($owner, $from), $from, $product, 'cancelled');
            },
        ];
        $this->admin();
        foreach ($kinds as $kind => $use) {
            $product = $this->product('TS ' . $kind);
            $coupon = $this->coupon('C' . $product . 'X', [$product]);
            $use($product);

            $page = $this->get('/admin/products/' . $product . '/delete')->body();
            self::assertStringContainsString('This product is in use and can only be archived.', $page, $kind);
            self::assertStringContainsString('Archive product', $page, $kind);
            self::assertStringNotContainsString('Delete permanently', $page, $kind);

            // Even a request that asks for the deletion only archives.
            $this->assertRedirect($this->post('/admin/products/' . $product . '/delete', ['expected' => 'delete']), '/admin/products/' . $product . '/edit');
            $row = $this->db->fetchOne('SELECT archived_at, is_active FROM nx_products WHERE id = ?', [$product]);
            self::assertNotNull($row, $kind);
            self::assertNotNull($row['archived_at'], $kind);
            self::assertSame(0, (int) $row['is_active'], $kind);
            self::assertSame((string) $product, $this->db->fetchValue('SELECT product_ids FROM nx_coupons WHERE id = ?', [$coupon]), 'Archiving changes no reference: ' . $kind);
            self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.archived' AND target_id = ?", [$product]), $kind);
        }
        // Orders and services keep their product.
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_order_items WHERE product_id IS NULL'));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_services WHERE product_id IS NULL'));

        // Archiving twice changes nothing.
        $archived = (int) $this->db->fetchValue("SELECT id FROM nx_products WHERE name = 'TS cancelled order'");
        $this->post('/admin/products/' . $archived . '/delete', ['expected' => 'archive']);
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.archived' AND target_id = ?", [$archived]));
        self::assertStringContainsString('This product is archived already', $this->get('/admin/products/' . $archived . '/delete')->body());
    }

    public function testAnOrderBetweenConfirmationAndExecutionArchivesTheProduct(): void
    {
        $product = $this->product('TS Race');
        $this->admin();
        self::assertStringContainsString('Delete permanently', $this->get('/admin/products/' . $product . '/delete')->body());

        // A customer orders while the confirmation page is open.
        $order = $this->order($this->createUser(), $product);

        $response = $this->post('/admin/products/' . $product . '/delete', ['expected' => 'delete']);
        $this->assertRedirect($response, '/admin/products/' . $product . '/edit');
        self::assertStringContainsString('so it has been archived instead of deleted', $this->followRedirect($response)->body());
        self::assertNotNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$product]));
        self::assertSame($product, (int) $this->db->fetchValue('SELECT product_id FROM nx_order_items WHERE order_id = ?', [$order['order_id']]));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.deleted'"));
    }

    public function testRestoreBringsTheProductBackInactive(): void
    {
        $product = $this->product('TS Back');
        $this->service($this->createUser(), $product);
        $this->admin();
        $this->post('/admin/products/' . $product . '/delete', ['expected' => 'archive']);

        $edit = $this->get('/admin/products/' . $product . '/edit')->body();
        self::assertStringContainsString('Archived since', $edit);
        self::assertStringNotContainsString('Delete or archive…', $edit);

        // While archived, the form cannot activate it.
        $form = $this->db->fetchOne('SELECT * FROM nx_products WHERE id = ?', [$product]) ?? [];
        $this->post('/admin/products/' . $product, [
            'category' => 'teamspeak', 'name' => 'TS Back', 'slug' => $form['slug'], 'price' => '5.00', 'setup_fee' => '0', 'currency' => 'EUR', 'billing_cycle' => 'monthly',
            'tax_rate' => '19', 'is_active' => '1', 'is_visible' => '1', 'config_slots' => '32',
        ]);
        self::assertSame(['is_active' => 0], $this->db->fetchOne('SELECT is_active FROM nx_products WHERE id = ?', [$product]));

        $this->assertRedirect($this->post('/admin/products/' . $product . '/restore'), '/admin/products/' . $product . '/edit');
        self::assertSame(['archived_at' => null, 'is_active' => 0], $this->db->fetchOne('SELECT archived_at, is_active FROM nx_products WHERE id = ?', [$product]));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.restored' AND target_id = ?", [$product]));
        self::assertStringContainsString('Delete or archive…', $this->get('/admin/products/' . $product . '/edit')->body());
        // Restoring again is harmless.
        $this->post('/admin/products/' . $product . '/restore');
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.restored' AND target_id = ?", [$product]));
    }

    public function testTheListHidesArchivedProductsBehindTheirTab(): void
    {
        $kept = $this->product('TS Catalog');
        $archived = $this->product('TS Archive');
        $this->service($this->createUser(), $archived);
        $this->admin();
        $this->post('/admin/products/' . $archived . '/delete', ['expected' => 'archive']);

        $list = $this->get('/admin/products')->body();
        self::assertStringContainsString('TS Catalog', $list);
        self::assertStringNotContainsString('TS Archive', $list);
        self::assertMatchesRegularExpression('#Catalog <span class="tab-count">1</span>#', $list);
        self::assertMatchesRegularExpression('#Archived <span class="tab-count">1</span>#', $list);
        self::assertStringContainsString('/admin/products/' . $kept . '/delete', $list);

        $archive = $this->get('/admin/products', ['archived' => '1'])->body();
        self::assertStringContainsString('TS Archive', $archive);
        self::assertStringNotContainsString('TS Catalog', $archive);
        self::assertStringContainsString('/admin/products/' . $archived . '/restore', $archive);
        // Inactive is a filter of its own (no longer called "archived").
        $this->db->update('nx_products', ['is_active' => 0], ['id' => $kept]);
        self::assertStringContainsString('TS Catalog', $this->get('/admin/products', ['active' => '0'])->body());
    }

    public function testPickersOfferArchivedProductsOnlyWhenAlreadySelected(): void
    {
        $kept = $this->product('TS Picker Kept');
        $archived = $this->product('TS Picker Archived');
        $this->service($this->createUser(), $archived);
        $coupon = $this->coupon('PICK10', [$archived]);
        $sale = $this->sale('Picker sale', [$kept]);
        $addon = $this->addon('Picker add-on', [$archived]);
        $bundle = $this->bundle('Picker bundle', [['product_id' => $kept], ['category' => 'vps']]);
        $this->admin();
        $this->post('/admin/products/' . $archived . '/delete', ['expected' => 'archive']);

        foreach (['/admin/coupons/create', '/admin/sales/create', '/admin/addons/create', '/admin/bundles/create', '/admin/sales/' . $sale, '/admin/bundles/' . $bundle] as $page) {
            $html = $this->get($page)->body();
            self::assertStringContainsString('TS Picker Kept', $html, $page);
            self::assertStringNotContainsString('TS Picker Archived', $html, $page);
        }
        // A coupon or add-on that has the archived product keeps it (with a note) – saving never drops it.
        foreach (['/admin/coupons/' . $coupon, '/admin/addons/' . $addon] as $page) {
            self::assertMatchesRegularExpression('#TS Picker Archived[^<]*\(archived\)#', $this->get($page)->body(), $page);
        }
    }

    public function testOnlyStaffWithProductsManageMayDeleteArchiveOrRestore(): void
    {
        $product = $this->product('TS Guarded');
        $archived = $this->product('TS Guarded Archive');
        $this->service($this->createUser(), $archived);
        $this->app->container()->get(ProductRepository::class)->archive($archived);

        // products.view: the list, but neither the confirmation page nor the actions.
        $this->actingAs($this->staffWith(['products.view']));
        $list = $this->get('/admin/products')->body();
        self::assertStringContainsString('TS Guarded', $list);
        self::assertStringNotContainsString('/admin/products/' . $product . '/delete', $list);
        self::assertSame(403, $this->get('/admin/products/' . $product . '/delete')->status());
        self::assertSame(403, $this->post('/admin/products/' . $product . '/delete', ['expected' => 'delete'])->status());
        self::assertSame(403, $this->post('/admin/products/' . $archived . '/restore')->status());
        self::assertStringNotContainsString('Delete or archive…', $this->get('/admin/products/' . $product . '/edit')->body());

        // Staff without products.view, and customers, do not get in at all.
        $this->actingAs($this->staffWith(['services.view']));
        self::assertSame(403, $this->get('/admin/products/' . $product . '/delete')->status());
        self::assertSame(403, $this->post('/admin/products/' . $product . '/delete', ['expected' => 'delete'])->status());
        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->get('/admin/products/' . $product . '/delete')->status());
        self::assertNotSame(302, $this->post('/admin/products/' . $product . '/delete', ['expected' => 'delete'])->status());
        self::assertNotSame(302, $this->post('/admin/products/' . $archived . '/restore')->status());

        // CSRF: without the token nothing happens, also for administrators.
        $this->admin();
        self::assertSame(419, $this->post('/admin/products/' . $product . '/delete', ['expected' => 'delete'], false)->status());
        self::assertSame(419, $this->post('/admin/products/' . $archived . '/restore', [], false)->status());
        // An unknown action or product is refused.
        $this->post('/admin/products/' . $product . '/delete', ['expected' => 'wipe']);
        self::assertSame(404, $this->get('/admin/products/999999/delete')->status());
        self::assertSame(404, $this->post('/admin/products/999999/delete', ['expected' => 'delete'])->status());

        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id IN (?, ?)', [$product, $archived]));
        self::assertNotNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$archived]));
        self::assertNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$product]));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action LIKE 'product.%'"));
    }

    public function testTheConfirmationPageShowsServicesCustomersAndOrdersOnlyWithTheirPermissions(): void
    {
        $product = $this->product('TS Private');
        $owner = $this->createUser(Role::CUSTOMER, ['email' => 'secret-owner@example.test']);
        $this->service($owner, $product, Service::STATUS_ACTIVE, ['name' => 'Secret Clan Server']);
        $buyer = $this->createUser(Role::CUSTOMER, ['email' => 'secret-buyer@example.test']);
        $order = $this->order($buyer, $product);
        $number = (string) $this->db->fetchValue('SELECT number FROM nx_orders WHERE id = ?', [$order['order_id']]);
        $page = fn (array $permissions): string => $this->asStaff($permissions)->get('/admin/products/' . $product . '/delete')->body();

        // products.manage alone: counts only.
        $html = $page(['products.view', 'products.manage']);
        self::assertStringContainsString('This product is in use and can only be archived.', $html);
        self::assertStringContainsString('1 service', $html);
        self::assertStringContainsString('1 order', $html);
        foreach (['Secret Clan Server', 'secret-owner@example.test', 'secret-buyer@example.test', $number, '/admin/services/', '/admin/orders/'] as $hidden) {
            self::assertStringNotContainsString($hidden, $html, $hidden);
        }
        // services.view: the services, but not their owners' e-mail addresses.
        $html = $page(['products.view', 'products.manage', 'services.view']);
        self::assertStringContainsString('Secret Clan Server', $html);
        self::assertStringNotContainsString('secret-owner@example.test', $html);
        self::assertStringNotContainsString($number, $html);
        // customers.view and orders.view: e-mail addresses and order numbers too.
        $html = $page(['products.view', 'products.manage', 'services.view', 'customers.view', 'orders.view']);
        self::assertStringContainsString('secret-owner@example.test', $html);
        self::assertStringContainsString($number, $html);
    }

    /**
     * @param list<string> $permissions
     */
    private function asStaff(array $permissions): self
    {
        $this->actingAs($this->staffWith($permissions));

        return $this;
    }

    public function testTheAdminApiListsArchivedProductsWithTheirDate(): void
    {
        $this->app->container()->get(\Nebrix\Settings\SettingsRepository::class)->set('api.enabled', true);
        $kept = $this->product('TS Api Kept');
        $archived = $this->product('TS Api Archived');
        $this->service($this->createUser(), $archived);
        $this->app->container()->get(ProductRepository::class)->archive($archived);
        $admin = $this->createUser(Role::ADMIN);
        $token = $this->app->container()->get(\Nebrix\Api\ApiTokenService::class)->create($admin, 'Test', ['admin:products:read'], 30, [], '127.0.0.1')['secret'];
        $api = function (string $uri) use ($token): array {
            $response = $this->app->handle(\Nebrix\Http\Request::create('GET', $uri, [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]));
            self::assertSame(200, $response->status());

            return array_column((array) json_decode($response->body(), true)['data'], 'archived_at', 'id');
        };
        $all = $api('/api/v1/admin/products?per_page=100');
        self::assertNull($all[$kept]);
        self::assertNotNull($all[$archived]);
        self::assertSame([$kept], array_keys($api('/api/v1/admin/products?per_page=100&archived=0')));
        self::assertSame([$archived], array_keys($api('/api/v1/admin/products?per_page=100&archived=1')));
    }
}
