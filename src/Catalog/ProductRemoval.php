<?php

declare(strict_types=1);

namespace Nebrix\Catalog;

use Nebrix\Billing\Coupons\CouponService;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Repository\ProductRepository;
use Nebrix\Website\CatalogCache;

/**
 * Deletes or archives products (Admin → Products → Delete, bulk deletion,
 * deleting a game). The decision is made inside one transaction, with the
 * product row locked first, on the data of that moment:
 *
 * - **Never used** (no service in any status, no order item, no package
 *   change – ProductUsage::contracts()): deleted permanently. The product is
 *   removed from the product lists of coupons, sales and add-ons and from
 *   the components of bundles; a coupon, sale or add-on left without any
 *   product (and, for add-ons, without a category) is deactivated – a
 *   coupon stays restricted to no product (an empty list would mean "all
 *   products") – and so is every bundle that lost a component (its
 *   discount would apply to fewer products). Cart items, server template
 *   links and the price history go with it.
 * - **Used**: archived. The row stays (orders, invoices, services,
 *   renewals, package changes and provisioning keep working), it becomes
 *   inactive and can no longer be ordered anywhere.
 *
 * Every order locks its product rows (OrderService) and every new order
 * item or service needs the product row through its foreign key, so an
 * order placed at the same time either waits for the deletion (and then
 * finds no product) or is seen by it (and the product is archived instead).
 * Package changes read the product with a shared lock for the same reason
 * (ProductRepository::lockInCatalog()).
 */
final class ProductRemoval
{
    public const DELETED = 'deleted';
    public const ARCHIVED = 'archived';
    /** Was archived already: nothing changed. */
    public const UNCHANGED = 'unchanged';
    public const MISSING = 'missing';

    /** Products per bulk request. */
    public const MAX_BULK = 200;

    public function __construct(
        private readonly Connection $db,
        private readonly ProductRepository $products,
        private readonly ProductUsage $usage,
        private readonly Clock $clock,
        private readonly CatalogCache $catalogCache,
    ) {
    }

    /**
     * Deletes the product when it was never used, else archives it.
     *
     * @return array{result: string, product: array<string, mixed>|null, contracts: array{services: int, order_items: int, orders: int, changes: int, used: bool}|null, cleaned: array<string, mixed>}
     */
    public function remove(int $id): array
    {
        $outcome = $this->db->transaction(function () use ($id): array {
            // First statement of the transaction: the row lock. Every read below sees what was
            // committed before the lock was granted (orders hold this lock while they insert).
            $product = $this->db->fetchOne('SELECT * FROM `nx_products` WHERE `id` = ? FOR UPDATE', [$id]);
            if ($product === null) {
                return ['result' => self::MISSING, 'product' => null, 'contracts' => null, 'cleaned' => []];
            }
            $contracts = $this->usage->contracts($id);
            if ($contracts['used']) {
                $archived = $this->products->archive($id);

                return ['result' => $archived ? self::ARCHIVED : self::UNCHANGED, 'product' => $product, 'contracts' => $contracts, 'cleaned' => []];
            }

            $cleaned = $this->cleanReferences($id);
            $this->db->run('DELETE FROM `nx_products` WHERE `id` = ?', [$id]);

            return ['result' => self::DELETED, 'product' => $product, 'contracts' => $contracts, 'cleaned' => $cleaned];
        });
        if (in_array($outcome['result'], [self::DELETED, self::ARCHIVED], true)) {
            // The cache validates itself against the products table; dropping it makes the change visible without a rebuild check.
            $this->catalogCache->forget();
        }

        return $outcome;
    }

    /**
     * Takes an archived product back into the catalog (inactive).
     */
    public function restore(int $id): bool
    {
        $restored = $this->products->restore($id);
        if ($restored) {
            $this->catalogCache->forget();
        }

        return $restored;
    }

    /**
     * Removes the product from coupons, sales, add-ons, bundles, server
     * templates, carts and the price history (inside the transaction).
     *
     * Entries of coupons/sales/add-ons/bundles: emptied = no product left (for
     * bundles: always – a bundle that lost a component is deactivated),
     * deactivated = was active and is inactive now.
     *
     * @return array{coupons: list<array{id: int, name: string, emptied: bool, deactivated: bool}>, sales: list<array{id: int, name: string, emptied: bool, deactivated: bool}>, addons: list<array{id: int, name: string, emptied: bool, deactivated: bool}>, bundles: list<array{id: int, name: string, emptied: bool, deactivated: bool}>, templates: int, cart_items: int, price_history: int}
     */
    private function cleanReferences(int $id): array
    {
        $now = $this->clock->nowString();
        $cleaned = ['coupons' => [], 'sales' => [], 'addons' => [], 'bundles' => [], 'templates' => 0, 'cart_items' => 0, 'price_history' => 0];

        // Coupons: an empty list means "all products" – a coupon only for this product stays restricted
        // (to no product, CouponService::NO_PRODUCTS) and is deactivated. Forever coupons of existing
        // services (package changes) therefore never start to apply to other products.
        foreach ($this->db->fetchAll('SELECT `id`, `code`, `product_ids`, `is_active` FROM `nx_coupons` WHERE FIND_IN_SET(?, `product_ids`) > 0 ORDER BY `id` FOR UPDATE', [(string) $id]) as $row) {
            $left = ProductUsage::without((string) $row['product_ids'], $id);
            $deactivate = $left === [] && (int) $row['is_active'] === 1;
            $this->db->update('nx_coupons', ['product_ids' => $left !== [] ? implode(',', $left) : CouponService::NO_PRODUCTS] + ($left === [] ? ['is_active' => 0] : []) + ['updated_at' => $now], ['id' => (int) $row['id']]);
            $cleaned['coupons'][] = ['id' => (int) $row['id'], 'name' => (string) $row['code'], 'emptied' => $left === [], 'deactivated' => $deactivate];
        }
        // Sales of selected products: without products the sale applies to nothing.
        foreach ($this->db->fetchAll('SELECT `id`, `name`, `scope`, `product_ids`, `is_active` FROM `nx_sales` WHERE FIND_IN_SET(?, `product_ids`) > 0 ORDER BY `id` FOR UPDATE', [(string) $id]) as $row) {
            $left = ProductUsage::without((string) $row['product_ids'], $id);
            $empty = $left === [] && (string) $row['scope'] === 'products';
            $this->db->update('nx_sales', ['product_ids' => $left !== [] ? implode(',', $left) : null] + ($empty ? ['is_active' => 0] : []) + ['updated_at' => $now], ['id' => (int) $row['id']]);
            $cleaned['sales'][] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'emptied' => $empty, 'deactivated' => $empty && (int) $row['is_active'] === 1];
        }
        // Add-ons: offered by products and/or categories; without either they are offered nowhere.
        foreach ($this->db->fetchAll('SELECT `id`, `name`, `product_ids`, `categories`, `is_active` FROM `nx_addons` WHERE FIND_IN_SET(?, `product_ids`) > 0 ORDER BY `id` FOR UPDATE', [(string) $id]) as $row) {
            $left = ProductUsage::without((string) $row['product_ids'], $id);
            $empty = $left === [] && trim((string) $row['categories']) === '';
            $this->db->update('nx_addons', ['product_ids' => $left !== [] ? implode(',', $left) : null] + ($empty ? ['is_active' => 0] : []) + ['updated_at' => $now], ['id' => (int) $row['id']]);
            $cleaned['addons'][] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'emptied' => $empty, 'deactivated' => $empty && (int) $row['is_active'] === 1];
        }
        // Bundles: the discount was meant for the whole set – a bundle that lost a component is deactivated
        // (with fewer components it would discount fewer products), staff check it before activating it again.
        foreach ($this->db->fetchAll("SELECT `id`, `name`, `components`, `is_active` FROM `nx_bundles` WHERE `components` LIKE '%product_id%' ORDER BY `id` FOR UPDATE") as $row) {
            $components = ProductUsage::components((string) $row['components']);
            $left = ProductUsage::withoutProduct($components, $id);
            if (count($left) === count($components)) {
                continue;
            }
            $this->db->update('nx_bundles', ['components' => json_encode($left, JSON_THROW_ON_ERROR), 'is_active' => 0, 'updated_at' => $now], ['id' => (int) $row['id']]);
            $cleaned['bundles'][] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'emptied' => true, 'deactivated' => (int) $row['is_active'] === 1];
        }
        $cleaned['templates'] = $this->db->run('DELETE FROM `nx_server_template_products` WHERE `product_id` = ?', [$id])->rowCount();
        $cleaned['cart_items'] = $this->db->run('DELETE FROM `nx_cart_items` WHERE `product_id` = ?', [$id])->rowCount();
        $cleaned['price_history'] = $this->db->run('DELETE FROM `nx_product_price_history` WHERE `product_id` = ?', [$id])->rowCount();

        return $cleaned;
    }
}
