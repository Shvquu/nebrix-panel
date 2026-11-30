<?php

declare(strict_types=1);

namespace Nebrix\Catalog;

use Nebrix\Database\Connection;
use Nebrix\Website\WebsiteCatalog;

/**
 * Where a product is used – the facts behind "delete or archive"
 * (Admin → Products → Delete):
 *
 * - **Contracts** (decide the outcome): services in any status, order items
 *   (orders of any status, also cancelled ones: invoices refer to them) and
 *   package changes from or to the product. A product with any of these is
 *   only archived; without, it can be deleted permanently.
 * - **Catalog references** (cleaned up by a deletion): coupons, sales and
 *   add-ons that list the product, bundles with it as a component, server
 *   templates offered for it, cart items, its price history.
 * - **Context** (shown only): upgrade group, product line on the website,
 *   landing pages that show it, its game.
 */
final class ProductUsage
{
    /** Service states in display order. */
    public const SERVICE_STATUSES = ['pending', 'provisioning', 'active', 'suspended', 'failed', 'cancelled', 'terminated'];

    /** Package changes that have not finished yet. */
    public const OPEN_CHANGES = ['pending_payment', 'scheduled', 'queued'];

    /** Rows listed per kind on the confirmation page. */
    private const LIST_LIMIT = 10;

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Contract counts of one product (consistent read: inside the removal
     * transaction after the product row was locked).
     *
     * @return array{services: int, order_items: int, orders: int, changes: int, used: bool}
     */
    public function contracts(int $id): array
    {
        return $this->contractsFor([$id])[$id];
    }

    /**
     * Contract counts of several products in four queries (bulk page).
     *
     * @param list<int> $ids
     * @return array<int, array{services: int, order_items: int, orders: int, changes: int, used: bool}>
     */
    public function contractsFor(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = ['services' => 0, 'order_items' => 0, 'orders' => 0, 'changes' => 0, 'used' => false];
        }
        if ($ids === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        foreach ($this->db->fetchAll('SELECT `product_id` AS `id`, COUNT(*) AS `n` FROM `nx_services` WHERE `product_id` IN (' . $in . ') GROUP BY `product_id`', $ids) as $row) {
            $result[(int) $row['id']]['services'] = (int) $row['n'];
        }
        foreach ($this->db->fetchAll('SELECT `product_id` AS `id`, COUNT(*) AS `n`, COUNT(DISTINCT `order_id`) AS `orders` FROM `nx_order_items` WHERE `product_id` IN (' . $in . ') GROUP BY `product_id`', $ids) as $row) {
            $result[(int) $row['id']]['order_items'] = (int) $row['n'];
            $result[(int) $row['id']]['orders'] = (int) $row['orders'];
        }
        foreach (['from_product_id', 'to_product_id'] as $column) {
            foreach ($this->db->fetchAll('SELECT `' . $column . '` AS `id`, COUNT(*) AS `n` FROM `nx_service_changes` WHERE `' . $column . '` IN (' . $in . ') GROUP BY `' . $column . '`', $ids) as $row) {
                $result[(int) $row['id']]['changes'] += (int) $row['n'];
            }
        }
        foreach ($result as $id => $counts) {
            $result[$id]['used'] = $counts['services'] > 0 || $counts['order_items'] > 0 || $counts['changes'] > 0;
        }

        return $result;
    }

    /**
     * What a bulk deletion would do with each product (existing ones, in
     * list order): delete (never used), archive (in use) or nothing (in use
     * and archived already) – the rules of ProductRemoval::remove().
     *
     * @param list<int> $ids
     * @return list<array{product: array<string, mixed>, contracts: array{services: int, order_items: int, orders: int, changes: int, used: bool}, action: string}>
     */
    public function plan(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT p.`id`, p.`name`, p.`slug`, p.`category`, p.`game_id`, p.`archived_at`, g.`name` AS `game_name` FROM `nx_products` p LEFT JOIN `nx_games` g ON g.`id` = p.`game_id`
             WHERE p.`id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY p.`category`, p.`sort_order`, p.`name`',
            $ids,
        );
        $contracts = $this->contractsFor(array_map(static fn (array $row): int => (int) $row['id'], $rows));
        $plan = [];
        foreach ($rows as $row) {
            $counts = $contracts[(int) $row['id']];
            $plan[] = ['product' => $row, 'contracts' => $counts, 'action' => !$counts['used'] ? 'delete' : ($row['archived_at'] !== null ? 'unchanged' : 'archive')];
        }

        return $plan;
    }

    /**
     * Everything the confirmation page shows for one product. Without the
     * matching permission of the viewer only counts are returned: the
     * latest services need services.view (their owners' e-mail addresses
     * also customers.view), the latest orders orders.view.
     *
     * @param array<string, mixed> $product row of nx_products
     * @return array<string, mixed>
     */
    public function report(array $product, bool $withServices = false, bool $withCustomers = false, bool $withOrders = false): array
    {
        $id = (int) $product['id'];
        $contracts = $this->contracts($id);

        $serviceStates = array_fill_keys(self::SERVICE_STATUSES, 0);
        foreach ($this->db->fetchAll('SELECT `status`, COUNT(*) AS `n` FROM `nx_services` WHERE `product_id` = ? GROUP BY `status`', [$id]) as $row) {
            $serviceStates[(string) $row['status']] = (int) $row['n'];
        }
        $orderStates = [];
        foreach ($this->db->fetchAll('SELECT o.`status`, COUNT(DISTINCT o.`id`) AS `n` FROM `nx_order_items` oi JOIN `nx_orders` o ON o.`id` = oi.`order_id` WHERE oi.`product_id` = ? GROUP BY o.`status` ORDER BY o.`status`', [$id]) as $row) {
            $orderStates[(string) $row['status']] = (int) $row['n'];
        }
        $changeStates = [];
        foreach ($this->db->fetchAll('SELECT `status`, COUNT(*) AS `n` FROM `nx_service_changes` WHERE `from_product_id` = ? OR `to_product_id` = ? GROUP BY `status` ORDER BY `status`', [$id, $id]) as $row) {
            $changeStates[(string) $row['status']] = (int) $row['n'];
        }

        return [
            'contracts' => $contracts,
            'used' => $contracts['used'],
            'action' => $contracts['used'] ? 'archive' : 'delete',
            'services' => [
                'total' => $contracts['services'],
                'by_status' => array_filter($serviceStates),
                // Services that still run or bill (not terminated or cancelled).
                'running' => array_sum(array_intersect_key($serviceStates, array_flip(['pending', 'provisioning', 'active', 'suspended', 'failed']))),
                'list' => $withServices ? $this->db->fetchAll(
                    'SELECT s.`id`, s.`name`, s.`status`' . ($withCustomers ? ', u.`email`' : '') . ' FROM `nx_services` s JOIN `nx_users` u ON u.`id` = s.`user_id` WHERE s.`product_id` = ? ORDER BY s.`id` DESC LIMIT ' . self::LIST_LIMIT,
                    [$id],
                ) : [],
            ],
            'orders' => [
                'total' => $contracts['orders'],
                'items' => $contracts['order_items'],
                'by_status' => $orderStates,
                'list' => $withOrders ? $this->db->fetchAll(
                    'SELECT DISTINCT o.`id`, o.`number`, o.`status`, o.`created_at` FROM `nx_order_items` oi JOIN `nx_orders` o ON o.`id` = oi.`order_id` WHERE oi.`product_id` = ? ORDER BY o.`id` DESC LIMIT ' . self::LIST_LIMIT,
                    [$id],
                ) : [],
            ],
            'changes' => [
                'total' => $contracts['changes'],
                'by_status' => $changeStates,
                'open' => array_sum(array_intersect_key($changeStates, array_flip(self::OPEN_CHANGES))),
            ],
            'carts' => $this->db->fetchOne('SELECT COUNT(*) AS `items`, COUNT(DISTINCT `cart_id`) AS `carts` FROM `nx_cart_items` WHERE `product_id` = ?', [$id]) ?? ['items' => 0, 'carts' => 0],
            'coupons' => array_map(fn (array $row): array => $row + ['only' => self::without((string) $row['product_ids'], $id) === []], $this->db->fetchAll(
                'SELECT `id`, `code`, `product_ids`, `is_active` FROM `nx_coupons` WHERE FIND_IN_SET(?, `product_ids`) > 0 ORDER BY `code` LIMIT 200',
                [(string) $id],
            )),
            'sales' => array_map(fn (array $row): array => $row + ['only' => self::without((string) $row['product_ids'], $id) === []], $this->db->fetchAll(
                "SELECT `id`, `name`, `product_ids`, `is_active` FROM `nx_sales` WHERE `scope` = 'products' AND FIND_IN_SET(?, `product_ids`) > 0 ORDER BY `name` LIMIT 200",
                [(string) $id],
            )),
            'addons' => array_map(fn (array $row): array => $row + ['only' => self::without((string) $row['product_ids'], $id) === [] && trim((string) $row['categories']) === ''], $this->db->fetchAll(
                'SELECT `id`, `name`, `product_ids`, `categories`, `is_active` FROM `nx_addons` WHERE FIND_IN_SET(?, `product_ids`) > 0 ORDER BY `name` LIMIT 200',
                [(string) $id],
            )),
            'bundles' => $this->bundles($id),
            'templates' => $this->db->fetchAll(
                'SELECT t.`id`, t.`name` FROM `nx_server_template_products` tp JOIN `nx_server_templates` t ON t.`id` = tp.`template_id` WHERE tp.`product_id` = ? ORDER BY t.`name` LIMIT 200',
                [$id],
            ),
            'price_history' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_product_price_history` WHERE `product_id` = ?', [$id]),
            'upgrade_group' => $this->upgradeGroup($product),
            'website_line' => $this->websiteLine($product),
            'landing_pages' => $this->landingPages($product),
            'game' => ($product['game_id'] ?? null) !== null ? $this->db->fetchOne('SELECT `id`, `name`, `is_active` FROM `nx_games` WHERE `id` = ?', [(int) $product['game_id']]) : null,
        ];
    }

    /**
     * Bundles with the product as a component: the components left after a
     * deletion and whether the bundle would still be valid (2 or more).
     *
     * @return list<array{id: int, name: string, is_active: bool, remaining: int, invalid: bool}>
     */
    public function bundles(int $id): array
    {
        $bundles = [];
        foreach ($this->db->fetchAll("SELECT `id`, `name`, `components`, `is_active` FROM `nx_bundles` WHERE `components` LIKE '%product_id%' ORDER BY `name` LIMIT 500") as $row) {
            $components = self::components((string) $row['components']);
            $remaining = self::withoutProduct($components, $id);
            if (count($remaining) === count($components)) {
                continue;
            }
            $bundles[] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'is_active' => (int) $row['is_active'] === 1, 'remaining' => count($remaining), 'invalid' => count($remaining) < 2];
        }

        return $bundles;
    }

    /**
     * Product IDs of a comma-separated list without one product.
     *
     * @return list<int>
     */
    public static function without(string $list, int $id): array
    {
        $ids = array_map('intval', array_map('trim', explode(',', $list)));

        return array_values(array_unique(array_filter($ids, static fn (int $value): bool => $value > 0 && $value !== $id)));
    }

    /**
     * Decoded bundle components ({product_id} or {category}); entries of
     * other shapes are kept as they are.
     *
     * @return list<mixed>
     */
    public static function components(string $json): array
    {
        $components = json_decode($json, true);

        return is_array($components) ? array_values($components) : [];
    }

    /**
     * @param list<mixed> $components
     * @return list<mixed>
     */
    public static function withoutProduct(array $components, int $id): array
    {
        return array_values(array_filter($components, static fn (mixed $component): bool => !(is_array($component) && isset($component['product_id']) && is_numeric($component['product_id']) && (int) $component['product_id'] === $id)));
    }

    /**
     * Other products of the upgrade group still in the catalog (services
     * of the group can no longer switch to an archived or deleted product).
     *
     * @param array<string, mixed> $product
     * @return array{name: string, others: int}|null
     */
    private function upgradeGroup(array $product): ?array
    {
        $group = trim((string) ($product['upgrade_group'] ?? ''));
        if ($group === '') {
            return null;
        }

        return ['name' => $group, 'others' => (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM `nx_products` WHERE `upgrade_group` = ? AND `id` <> ? AND `archived_at` IS NULL',
            [$group, (int) $product['id']],
        )];
    }

    /**
     * The product line (tab) on the website and its other public products.
     *
     * @param array<string, mixed> $product
     * @return array{name: string, others: int}|null
     */
    private function websiteLine(array $product): ?array
    {
        $line = trim((string) ($product['website_line'] ?? ''));
        if ($line === '') {
            return null;
        }

        return ['name' => $line, 'others' => (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM `nx_products` WHERE `category` = ? AND `website_line` = ? AND `id` <> ? AND `archived_at` IS NULL AND `is_active` = 1 AND `is_visible` = 1 AND `customer_group_id` IS NULL',
            [(string) $product['category'], $line, (int) $product['id']],
        )];
    }

    /**
     * Landing pages whose package section shows the product (its product
     * page, and its product line when the landing page names one) with the
     * number of other public packages that stay on them.
     *
     * @param array<string, mixed> $product
     * @return list<array<string, mixed>>
     */
    private function landingPages(array $product): array
    {
        $pages = [];
        foreach (WebsiteCatalog::PAGES as $key => $page) {
            if (in_array((string) $product['category'], $page['categories'], true)) {
                $pages[] = $key;
            }
        }
        if ($pages === []) {
            return [];
        }
        $line = trim((string) ($product['website_line'] ?? ''));
        $rows = $this->db->fetchAll(
            'SELECT `id`, `slug`, `hero_title`, `status`, `product_line` FROM `nx_landing_pages` WHERE `website_page` IN (' . implode(', ', array_fill(0, count($pages), '?')) . ')
               AND (`product_line` IS NULL OR `product_line` = \'\' OR `product_line` = ?) ORDER BY `slug` LIMIT 50',
            [...$pages, $line],
        );
        foreach ($rows as $index => $row) {
            $sameLine = trim((string) ($row['product_line'] ?? '')) !== '';
            $rows[$index]['others'] = (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM `nx_products` WHERE `category` = ? AND `id` <> ? AND `archived_at` IS NULL AND `is_active` = 1 AND `is_visible` = 1 AND `customer_group_id` IS NULL' . ($sameLine ? ' AND `website_line` = ?' : ''),
                $sameLine ? [(string) $product['category'], (int) $product['id'], $line] : [(string) $product['category'], (int) $product['id']],
            );
        }

        return $rows;
    }
}
