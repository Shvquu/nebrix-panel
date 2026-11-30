<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use Nebrix\Auth\Role;
use Nebrix\Billing\Coupons\CouponService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * The product pickers of coupons, sales, add-ons and bundles never drop a
 * selected product (also beyond 500 products, also archived ones), and a
 * restricted coupon is only made valid for all products by an explicit
 * choice (regression of the catalog review, finding 2).
 */
final class ProductPickerTest extends FeatureTestCase
{
    use CatalogFixtures;

    /** 500 products that sort before the selected one in every picker. */
    private function manyProducts(): void
    {
        $now = $this->clock()->nowString();
        for ($i = 0; $i < 500; $i++) {
            $this->db->insert('nx_products', [
                'category' => 'teamspeak', 'name' => 'AAA Voice ' . $i, 'slug' => 'aaa-voice-' . $i, 'price' => 100, 'setup_fee' => 0, 'currency' => 'EUR', 'billing_cycle' => 'monthly',
                'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function couponForm(array $extra = []): array
    {
        return $extra + ['code' => 'ONLYOLD', 'type' => 'percent', 'amount' => '10', 'duration' => 'once', 'max_uses_per_customer' => '1', 'is_active' => '1'];
    }

    public function testPickersKeepSelectedProductsBeyondTheLimit(): void
    {
        $this->manyProducts();
        $archived = $this->product('ZZZ Old Voice');
        $this->app->container()->get(ProductRepository::class)->archive($archived);
        $coupon = $this->coupon('ONLYOLD', [$archived]);
        $sale = $this->sale('Old sale', [$archived]);
        $addon = $this->addon('Old add-on', [$archived]);
        $bundle = $this->bundle('Old bundle', [['product_id' => $archived], ['category' => 'vps']]);
        $this->actingAs($this->createUser(Role::ADMIN));

        foreach (['/admin/coupons/' . $coupon, '/admin/sales/' . $sale, '/admin/addons/' . $addon, '/admin/bundles/' . $bundle] as $page) {
            $html = $this->get($page)->body();
            self::assertStringContainsString('value="' . $archived . '" checked', $html, $page);
            self::assertMatchesRegularExpression('#ZZZ Old Voice[^<]*\(archived\)#', $html, $page);
        }
        // New forms list at most 500 products of the catalog, archived ones not at all.
        $create = $this->get('/admin/coupons/create')->body();
        self::assertStringNotContainsString('ZZZ Old Voice', $create);
        self::assertSame(500, substr_count($create, 'name="product_ids[]"'));

        // Saving the form as rendered keeps the product.
        $this->post('/admin/coupons/' . $coupon, $this->couponForm(['product_scope' => 'selected', 'product_ids' => [(string) $archived]]));
        self::assertSame(['product_ids' => (string) $archived, 'is_active' => 1], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$coupon]));
    }

    public function testARestrictedCouponBecomesValidForAllProductsOnlyByAnExplicitChoice(): void
    {
        $product = $this->product('TS Coupon');
        $coupon = $this->coupon('ONLYOLD', [$product]);
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('<option value="selected" selected>', $this->get('/admin/coupons/' . $coupon)->body());

        // Without products and without the choice (e.g. a product that was not in the picker): refused.
        $this->post('/admin/coupons/' . $coupon, $this->couponForm());
        self::assertSame((string) $product, $this->db->fetchValue('SELECT product_ids FROM nx_coupons WHERE id = ?', [$coupon]));
        self::assertStringContainsString('Choose at least one product, or choose &quot;All products&quot;.', $this->get('/admin/coupons/' . $coupon)->body());
        $this->post('/admin/coupons/' . $coupon, $this->couponForm(['product_scope' => 'selected']));
        self::assertSame((string) $product, $this->db->fetchValue('SELECT product_ids FROM nx_coupons WHERE id = ?', [$coupon]));

        // "All products" chosen explicitly: valid for every product (selected boxes are ignored).
        $this->post('/admin/coupons/' . $coupon, $this->couponForm(['product_scope' => 'all', 'product_ids' => [(string) $product]]));
        self::assertNull($this->db->fetchValue('SELECT product_ids FROM nx_coupons WHERE id = ?', [$coupon]));
        self::assertStringContainsString('<option value="all" selected>', $this->get('/admin/coupons/' . $coupon)->body());
        // A coupon for all products saved without products stays one; a new coupon without products too.
        $this->post('/admin/coupons/' . $coupon, $this->couponForm());
        self::assertNull($this->db->fetchValue('SELECT product_ids FROM nx_coupons WHERE id = ?', [$coupon]));
        $this->post('/admin/coupons', $this->couponForm(['code' => 'EVERYTHING']));
        self::assertSame(['product_ids' => null], $this->db->fetchOne("SELECT product_ids FROM nx_coupons WHERE code = 'EVERYTHING'"));
    }

    public function testACouponWhoseProductsWereDeletedSaysSoAndStaysRestricted(): void
    {
        $product = $this->product('TS Gone');
        $coupon = $this->coupon('GONE', [$product]);
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->post('/admin/products/' . $product . '/delete', ['expected' => 'delete']);
        self::assertSame(CouponService::NO_PRODUCTS, $this->db->fetchValue('SELECT product_ids FROM nx_coupons WHERE id = ?', [$coupon]));

        $html = $this->get('/admin/coupons/' . $coupon)->body();
        self::assertStringContainsString('All products of this coupon were deleted, so it applies to no product.', $html);
        self::assertStringContainsString('<option value="selected" selected>', $html);
        $this->post('/admin/coupons/' . $coupon, $this->couponForm(['code' => 'GONE']));
        self::assertSame(CouponService::NO_PRODUCTS, $this->db->fetchValue('SELECT product_ids FROM nx_coupons WHERE id = ?', [$coupon]), 'Saving does not turn it into a coupon for all products.');
    }
}
