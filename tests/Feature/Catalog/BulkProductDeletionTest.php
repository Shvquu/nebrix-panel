<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Catalog;

use Nebrix\Auth\Role;
use Nebrix\Catalog\ProductRemoval;
use Nebrix\Game\GameRepository;
use Nebrix\Repository\ProductRepository;
use Nebrix\Service\Service;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\MarketingTestHelpers;

/**
 * Bulk deletion in Admin → Products: filters by game and category, the
 * checkboxes (also "select all" without JavaScript), the confirmation page
 * with the outcome per product, the mixed result (deleted, archived,
 * unchanged), an order in between, limits, permissions and CSRF.
 */
final class BulkProductDeletionTest extends FeatureTestCase
{
    use CatalogFixtures;
    use MarketingTestHelpers;

    private function game(string $name, string $slug): int
    {
        return $this->app->container()->get(GameRepository::class)->save(null, ['name' => $name, 'slug' => $slug, 'is_active' => 1, 'sort_order' => 0, 'egg_id' => 5]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function gameProduct(string $name, int $game, array $extra = []): int
    {
        return $this->product($name, 500, $extra + ['category' => 'minecraft', 'game_id' => $game, 'provisioning_config' => ['memory_mb' => 4096, 'disk_mb' => 10240, 'cpu_percent' => 100]]);
    }

    /**
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private function selection(array $ids): array
    {
        return ['ids' => array_map('strval', $ids)];
    }

    public function testTheListFiltersByGameAndCategoryAndSelectsAllWithoutJavaScript(): void
    {
        $rust = $this->game('Rust', 'rust');
        $valheim = $this->game('Valheim', 'valheim');
        $this->gameProduct('Rust Basic', $rust);
        $this->gameProduct('Rust Pro', $rust);
        $this->gameProduct('Valheim 4 GB', $valheim);
        $this->product('TS Voice');
        $this->actingAs($this->createUser(Role::ADMIN));

        $list = $this->get('/admin/products', ['game' => (string) $rust])->body();
        self::assertStringContainsString('Rust Basic', $list);
        self::assertStringContainsString('Rust Pro', $list);
        self::assertStringNotContainsString('Valheim 4 GB', $list);
        self::assertStringNotContainsString('TS Voice', $list);
        self::assertStringContainsString('<option value="' . $rust . '" selected>Rust</option>', $list, 'The game filter keeps the game IDs.');
        self::assertStringContainsString('<option value="' . $valheim . '">Valheim</option>', $list);
        self::assertSame(2, substr_count($list, 'name="ids[]"'));
        self::assertSame(0, substr_count($list, 'name="ids[]" value="') - substr_count($list, 'form="bulk-form"'), 'Every box belongs to the bulk form.');
        self::assertStringNotContainsString(' checked>', $list);
        self::assertStringContainsString('<input type="checkbox" data-bulk-all hidden', $list, 'The header box needs JavaScript and is hidden without it.');
        self::assertStringContainsString('select=all', $list, 'Without JavaScript a link selects all.');
        $all = $this->get('/admin/products', ['game' => (string) $rust, 'select' => 'all'])->body();
        self::assertSame(2, substr_count($all, ' checked>'));

        $teamspeak = $this->get('/admin/products', ['category' => 'teamspeak'])->body();
        self::assertStringContainsString('TS Voice', $teamspeak);
        self::assertStringNotContainsString('Rust Basic', $teamspeak);
        // An unknown game shows everything.
        self::assertStringContainsString('Valheim 4 GB', $this->get('/admin/products', ['game' => '99999'])->body());
        // No boxes in the archive tab.
        self::assertStringNotContainsString('name="ids[]"', $this->get('/admin/products', ['archived' => '1'])->body());
    }

    public function testBulkDeletionDeletesUnusedAndArchivesUsedProducts(): void
    {
        $rust = $this->game('Rust', 'rust');
        $unused = $this->gameProduct('Rust Basic', $rust);
        $used = $this->gameProduct('Rust Pro', $rust);
        $archived = $this->gameProduct('Rust Legacy', $rust);
        $other = $this->product('TS Voice');
        $owner = $this->createUser();
        $this->service($owner, $used, Service::STATUS_SUSPENDED);
        $this->service($owner, $archived, Service::STATUS_TERMINATED);
        $this->app->container()->get(ProductRepository::class)->archive($archived);
        // A coupon only for products of the selection: left without products → deactivated.
        $coupon = $this->coupon('RUST20', [$unused, $used]);
        $this->actingAs($this->createUser(Role::ADMIN));

        $page = $this->get('/admin/products/bulk', $this->selection([$unused, $used, $archived]));
        self::assertSame(200, $page->status());
        $html = $page->body();
        self::assertStringContainsString('3 products selected', $html);
        self::assertMatchesRegularExpression('#Rust Basic.*?never used.*?will be deleted#s', $html);
        self::assertMatchesRegularExpression('#Rust Pro.*?1 service.*?will be archived#s', $html);
        self::assertMatchesRegularExpression('#Rust Legacy.*?archived already#s', $html);
        self::assertStringContainsString('Delete 1 and archive 1 products', $html);
        self::assertStringNotContainsString('TS Voice', $html);

        $response = $this->post('/admin/products/bulk/delete', $this->selection([$unused, $used, $archived]) + ['expected' => [(string) $unused => 'delete', (string) $used => 'archive', (string) $archived => 'unchanged']]);
        $this->assertRedirect($response, '/admin/products/bulk/result');
        $result = $this->followRedirect($response)->body();
        self::assertStringContainsString('1 deleted, 1 archived, 1 unchanged.', $result);
        self::assertMatchesRegularExpression('#Rust Basic.*?badge-sentence badge-danger">deleted#s', $result);
        self::assertMatchesRegularExpression('#Rust Pro.*?badge-sentence badge-warning">archived#s', $result);
        self::assertMatchesRegularExpression('#Rust Legacy.*?unchanged#s', $result);
        self::assertStringContainsString('/admin/products?archived=1', $result);

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$unused]));
        self::assertNotNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$used]));
        self::assertNotNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$archived]));
        self::assertNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$other]));
        self::assertSame(['product_ids' => (string) $used, 'is_active' => 1], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$coupon]), 'Only the deleted product leaves the coupon.');
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.deleted' AND target_id = ?", [$unused]));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'product.archived' AND target_id = ?", [$used]));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE target_id = ? AND action LIKE 'product.%'", [$archived]));

        // The result is shown once; reloading it repeats nothing.
        $this->assertRedirect($this->get('/admin/products/bulk/result'), '/admin/products');
    }

    public function testCouponsLeftWithoutProductsByABulkDeletionAreDeactivated(): void
    {
        $first = $this->product('TS One');
        $second = $this->product('TS Two');
        $coupon = $this->coupon('BOTH', [$first, $second]);
        $this->actingAs($this->createUser(Role::ADMIN));
        $response = $this->post('/admin/products/bulk/delete', $this->selection([$first, $second]));
        self::assertStringContainsString('Coupon &quot;BOTH&quot; applied only to this product', $this->followRedirect($response)->body());
        self::assertSame(['product_ids' => \Nebrix\Billing\Coupons\CouponService::NO_PRODUCTS, 'is_active' => 0], $this->db->fetchOne('SELECT product_ids, is_active FROM nx_coupons WHERE id = ?', [$coupon]));
    }

    public function testAProductOrderedAfterTheConfirmationIsArchived(): void
    {
        $race = $this->product('TS Race');
        $calm = $this->product('TS Calm');
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertSame(2, substr_count($this->get('/admin/products/bulk', $this->selection([$race, $calm]))->body(), 'will be deleted'));

        $this->order($this->createUser(), $race);

        $result = $this->followRedirect($this->post('/admin/products/bulk/delete', $this->selection([$race, $calm]) + ['expected' => [(string) $race => 'delete', (string) $calm => 'delete']]))->body();
        self::assertMatchesRegularExpression('#TS Race.*?archived.*?used in the meantime#s', $result);
        self::assertNotNull($this->db->fetchValue('SELECT archived_at FROM nx_products WHERE id = ?', [$race]));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$calm]));
    }

    public function testSelectionsAreValidatedAndLimited(): void
    {
        $product = $this->product('TS Limit');
        $this->actingAs($this->createUser(Role::ADMIN));

        $this->assertRedirect($this->get('/admin/products/bulk'), '/admin/products');
        self::assertStringContainsString('Select at least one product.', $this->get('/admin/products')->body());
        $this->assertRedirect($this->get('/admin/products/bulk', ['ids' => ['abc', '-1', '0', '1 OR 1=1']]), '/admin/products');
        $this->assertRedirect($this->get('/admin/products/bulk', ['ids' => '5']), '/admin/products');
        $this->assertRedirect($this->get('/admin/products/bulk', ['ids' => ['999999']]), '/admin/products');
        self::assertStringContainsString('The selected products no longer exist.', $this->get('/admin/products')->body());

        $tooMany = array_map('strval', range(1, ProductRemoval::MAX_BULK + 1));
        $this->assertRedirect($this->get('/admin/products/bulk', ['ids' => $tooMany]), '/admin/products');
        self::assertStringContainsString('Select at most 200 products at once.', $this->get('/admin/products')->body());
        $this->assertRedirect($this->post('/admin/products/bulk/delete', ['ids' => $tooMany]), '/admin/products');
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$product]), 'Nothing is deleted when the selection is too large.');
        // Duplicates count once.
        self::assertStringContainsString('1 product selected', $this->get('/admin/products/bulk', ['ids' => [(string) $product, (string) $product]])->body());
    }

    public function testOnlyStaffWithProductsManageUseBulkDeletion(): void
    {
        $product = $this->product('TS Guarded');
        $this->actingAs($this->staffWith(['products.view']));
        self::assertStringNotContainsString('name="ids[]"', $this->get('/admin/products')->body());
        self::assertSame(403, $this->get('/admin/products/bulk', $this->selection([$product]))->status());
        self::assertSame(403, $this->post('/admin/products/bulk/delete', $this->selection([$product]))->status());
        self::assertSame(403, $this->get('/admin/products/bulk/result')->status());

        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->get('/admin/products/bulk', $this->selection([$product]))->status());
        self::assertNotSame(302, $this->post('/admin/products/bulk/delete', $this->selection([$product]))->status());

        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertSame(419, $this->post('/admin/products/bulk/delete', $this->selection([$product]), false)->status());
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM nx_products WHERE id = ?', [$product]));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM nx_audit_log WHERE action LIKE 'product.%'"));
    }
}
