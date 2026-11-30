<?php

declare(strict_types=1);

namespace Nebrix\Repository;

use Nebrix\Catalog\ProductPricing;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

class ProductRepository
{
    private const WRITABLE = [
        'category', 'name', 'slug', 'description', 'features', 'price', 'setup_fee', 'currency', 'billing_cycle', 'billing_cycles',
        'tax_rate_bp', 'stock', 'is_visible', 'is_active', 'auto_provision', 'integration_id', 'provisioning_config',
        'customer_group_id', 'sort_order', 'upgrade_group', 'website_line', 'promo_bp', 'promo_starts_at', 'promo_ends_at',
        'game_id',
    ];

    /**
     * SQL condition on a product row aliased "p": the product belongs to no
     * game or to an active one. Products of a deactivated game cannot be
     * ordered anywhere (store, cart, REST API, package changes); services
     * that already exist keep running and renewing.
     */
    public const GAME_ACTIVE = '(p.`game_id` IS NULL OR EXISTS (SELECT 1 FROM `nx_games` g WHERE g.`id` = p.`game_id` AND g.`is_active` = 1))';

    /**
     * SQL condition on a product row aliased "p": the product is not
     * archived (Admin → Products → Delete). Archived products are kept for
     * the orders, invoices and services that refer to them but cannot be
     * ordered anywhere – also when is_active was set again by hand.
     */
    public const NOT_ARCHIVED = 'p.`archived_at` IS NULL';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->decode($this->db->fetchOne('SELECT * FROM `nx_products` WHERE `id` = ?', [$id]));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug): ?array
    {
        return $this->decode($this->db->fetchOne('SELECT * FROM `nx_products` WHERE `slug` = ?', [$slug]));
    }

    /**
     * Filters: category, search (name), active ('1'/'0'), archived ('0' =
     * the catalog without archived products, '1' = only archived ones,
     * '' = all) and game (game ID).
     *
     * @param array{category?: string, search?: string, active?: string, archived?: string, game?: int|string|null} $filters
     * @return list<array<string, mixed>>
     */
    public function all(array $filters = []): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($filters['category'] ?? '') !== '') {
            $where[] = 'p.`category` = ?';
            $params[] = $filters['category'];
        }
        if (($filters['archived'] ?? '') !== '') {
            $where[] = $filters['archived'] === '1' ? 'p.`archived_at` IS NOT NULL' : self::NOT_ARCHIVED;
        }
        if ((int) ($filters['game'] ?? 0) > 0) {
            $where[] = 'p.`game_id` = ?';
            $params[] = (int) $filters['game'];
        }
        if (($filters['search'] ?? '') !== '') {
            $where[] = 'p.`name` LIKE ?';
            $params[] = '%' . addcslashes((string) $filters['search'], '%_\\') . '%';
        }
        if (($filters['active'] ?? '') !== '') {
            $where[] = 'p.`is_active` = ?';
            $params[] = $filters['active'] === '1' ? 1 : 0;
        }

        return array_map(
            fn (array $row): array => (array) $this->decode($row),
            $this->db->fetchAll(
                'SELECT p.*, i.`name` AS integration_name, i.`type` AS integration_type,
                    (SELECT COUNT(*) FROM `nx_services` s WHERE s.`product_id` = p.`id` AND s.`status` IN (\'active\', \'suspended\', \'provisioning\', \'pending\')) AS active_services
                 FROM `nx_products` p LEFT JOIN `nx_integrations` i ON i.`id` = p.`integration_id`
                 WHERE ' . implode(' AND ', $where) . ' ORDER BY p.`category`, p.`sort_order`, p.`name`',
                $params,
            ),
        );
    }

    /**
     * Products a customer may order (in stock and isOrderable()).
     *
     * @return list<array<string, mixed>>
     */
    public function orderable(?int $customerGroupId): array
    {
        return array_map(
            fn (array $row): array => (array) $this->decode($row),
            $this->db->fetchAll(
                'SELECT p.* FROM `nx_products` p
                 WHERE p.`is_active` = 1 AND p.`is_visible` = 1 AND (p.`stock` IS NULL OR p.`stock` > 0)
                   AND (p.`customer_group_id` IS NULL OR p.`customer_group_id` = ?)
                   AND ' . self::NOT_ARCHIVED . ' AND ' . self::GAME_ACTIVE . '
                 ORDER BY p.`category`, p.`sort_order`, p.`price`',
                [$customerGroupId ?? 0],
            ),
        );
    }

    /**
     * Whether a customer of the group may order the product: active, not
     * archived, visible, for everyone or for this group, and of no game or
     * an active one (the rules of orderable() for one product; stock is
     * checked by the caller).
     *
     * @param array<string, mixed> $product
     */
    public function isOrderable(array $product, ?int $customerGroupId): bool
    {
        return (bool) $product['is_active'] && self::isArchived($product) === false && (bool) $product['is_visible']
            && ($product['customer_group_id'] === null || (int) $product['customer_group_id'] === $customerGroupId)
            && $this->gameActive($product);
    }

    /**
     * SQL condition for the product pickers of the administration (coupons,
     * sales, add-ons, bundles, server templates): products in the catalog
     * plus archived ones that are selected already – so saving a form
     * never drops a product it had (a coupon without products would apply
     * to every product).
     *
     * @param list<int|string> $selected product IDs selected in the form
     * @param string $alias table alias of nx_products ('' = none)
     */
    public static function pickerCondition(array $selected, string $alias = ''): string
    {
        $prefix = $alias !== '' ? $alias . '.' : '';
        $ids = array_values(array_unique(array_filter(array_map('intval', $selected), static fn (int $id): bool => $id > 0)));

        return '(' . $prefix . '`archived_at` IS NULL' . ($ids !== [] ? ' OR ' . $prefix . '`id` IN (' . implode(', ', $ids) . ')' : '') . ')';
    }

    /**
     * Rows for the product pickers of coupons, sales, add-ons and bundles:
     * every selected product (whatever its state, never cut off by the
     * limit) plus up to $limit products of the catalog that meet the
     * condition – a picker that dropped a selected product would remove it
     * from the list on the next save.
     *
     * @param list<int|string> $selected product IDs selected in the form
     * @param string $condition fixed SQL condition on nx_products (from code, never from input)
     * @return list<array{id: int, name: string, category: string, currency: string, is_active: int, archived_at: string|null}>
     */
    public function pickerRows(array $selected, string $condition = '1 = 1', int $limit = 500): array
    {
        $columns = '`id`, `name`, `category`, `currency`, `is_active`, `archived_at`';
        $ids = array_values(array_unique(array_filter(array_map('intval', $selected), static fn (int $id): bool => $id > 0)));
        $rows = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->fetchAll('SELECT ' . $columns . ' FROM `nx_products` WHERE `id` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $row) {
                $rows[(int) $row['id']] = $row;
            }
        }
        foreach ($this->db->fetchAll('SELECT ' . $columns . ' FROM `nx_products` WHERE `archived_at` IS NULL AND (' . $condition . ') ORDER BY `is_active` DESC, `category`, `name` LIMIT ' . max(1, $limit)) as $row) {
            $rows[(int) $row['id']] ??= $row;
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [-(int) $a['is_active'], (string) $a['category'], (string) $a['name'], (int) $a['id']] <=> [-(int) $b['is_active'], (string) $b['category'], (string) $b['name'], (int) $b['id']]);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'category' => (string) $row['category'], 'currency' => (string) $row['currency'],
            'is_active' => (int) $row['is_active'], 'archived_at' => $row['archived_at'] !== null ? (string) $row['archived_at'] : null,
        ], $rows);
    }

    /**
     * Whether the product is archived (NOT_ARCHIVED for one product).
     *
     * @param array<string, mixed> $product
     */
    public static function isArchived(array $product): bool
    {
        return ($product['archived_at'] ?? null) !== null;
    }

    /**
     * Archives a product that is in use (inside the caller's transaction):
     * it stays for its orders, invoices and services but is no longer
     * active, orderable or listed. False when it was archived already.
     */
    public function archive(int $id): bool
    {
        $now = $this->clock->nowString();

        return $this->db->run(
            'UPDATE `nx_products` SET `archived_at` = ?, `is_active` = 0, `updated_at` = ? WHERE `id` = ? AND `archived_at` IS NULL',
            [$now, $now, $id],
        )->rowCount() === 1;
    }

    /**
     * Takes an archived product back into the catalog – inactive, so staff
     * check it before it is sold again. False when it was not archived.
     */
    public function restore(int $id): bool
    {
        return $this->db->run(
            'UPDATE `nx_products` SET `archived_at` = NULL, `is_active` = 0, `updated_at` = ? WHERE `id` = ? AND `archived_at` IS NOT NULL',
            [$this->clock->nowString(), $id],
        )->rowCount() === 1;
    }

    /**
     * Number of products in the catalog and in the archive (tabs of the
     * admin list).
     *
     * @return array{catalog: int, archived: int}
     */
    public function archiveCounts(): array
    {
        $row = $this->db->fetchOne('SELECT COUNT(*) - COUNT(`archived_at`) AS `catalog`, COUNT(`archived_at`) AS `archived` FROM `nx_products`') ?? [];

        return ['catalog' => (int) ($row['catalog'] ?? 0), 'archived' => (int) ($row['archived'] ?? 0)];
    }

    /**
     * Whether the product belongs to no game or to an active one
     * (GAME_ACTIVE for one product).
     *
     * @param array<string, mixed> $product
     */
    public function gameActive(array $product): bool
    {
        $gameId = $product['game_id'] ?? null;
        if ($gameId === null) {
            return true;
        }

        return $this->db->fetchValue('SELECT 1 FROM `nx_games` WHERE `id` = ? AND `is_active` = 1', [(int) $gameId]) !== null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $data = $this->filter($data);
        $now = $this->clock->nowString();
        $id = $this->db->insert('nx_products', $data + ['created_at' => $now, 'updated_at' => $now]);
        $this->recordPrice($id, (int) ($data['price'] ?? 0), $now);
        $this->recordCyclePrices($id, $now);

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     */
    /**
     * Updates a product and records changed list prices. The row is locked
     * first: a product deleted meanwhile (Admin → Products → Delete) is not
     * written to and gets no price history rows (the history has no foreign
     * key). Returns false when the product no longer exists.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $data = $this->filter($data);
        $data['updated_at'] = $this->clock->nowString();

        return $this->db->transaction(function () use ($id, $data): bool {
            $current = $this->db->fetchOne('SELECT `price` FROM `nx_products` WHERE `id` = ? FOR UPDATE', [$id]);
            if ($current === null) {
                return false;
            }
            $this->db->update('nx_products', $data, ['id' => $id]);
            if (array_key_exists('price', $data) && (int) $current['price'] !== (int) $data['price']) {
                $this->recordPrice($id, (int) $data['price'], $data['updated_at']);
            }
            if (array_key_exists('price', $data) || array_key_exists('billing_cycles', $data) || array_key_exists('billing_cycle', $data)) {
                $this->recordCyclePrices($id, $data['updated_at']);
            }

            return true;
        });
    }

    /**
     * Locks product rows for an order (ordered by ID, so parallel orders
     * never deadlock) and returns them by ID.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function lockMany(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        if ($ids === []) {
            return [];
        }
        $products = [];
        foreach ($this->db->fetchAll('SELECT * FROM `nx_products` WHERE `id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY `id` FOR UPDATE', $ids) as $row) {
            $products[(int) $row['id']] = (array) $this->decode($row);
        }

        return $products;
    }

    /**
     * Whether the product still exists and is not archived, read with a
     * shared lock (inside the caller's transaction): a deletion or archiving
     * that runs at the same time waits for the caller, or the caller sees
     * its result (package changes, which have no foreign key on the product).
     */
    public function lockInCatalog(int $id): bool
    {
        return $this->db->fetchValue('SELECT `id` FROM `nx_products` WHERE `id` = ? AND `archived_at` IS NULL LOCK IN SHARE MODE', [$id]) !== null;
    }

    /**
     * Takes units of stock of a locked product (lockMany()). Returns false
     * when not enough units are left; unlimited stock always succeeds.
     */
    public function takeStock(int $id, int $units): bool
    {
        if ($units <= 0) {
            return true;
        }
        $stock = $this->db->fetchValue('SELECT `stock` FROM `nx_products` WHERE `id` = ? FOR UPDATE', [$id]);
        if ($stock === null) {
            return true;
        }
        if ((int) $stock < $units) {
            return false;
        }

        return $this->db->run('UPDATE `nx_products` SET `stock` = `stock` - ? WHERE `id` = ? AND `stock` >= ?', [$units, $id, $units])->rowCount() === 1;
    }

    /**
     * Lowest list price of the product in the 30 days before a moment (the
     * reference for announced price reductions, § 11 PAngV). Null when no
     * price is recorded for that time.
     */
    public function lowestPriceBefore(int $id, string $moment, int $days = 30, ?string $cycle = null): ?int
    {
        $since = (new \DateTimeImmutable($moment, new \DateTimeZone('UTC')))->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
        // Prices of the product's own billing cycle (NULL) or of one additional cycle.
        $cycleSql = $cycle === null ? '`billing_cycle` IS NULL' : '`billing_cycle` = ?';
        $cycleParams = $cycle === null ? [] : [$cycle];
        // The price valid at the start of the window and every price set within it.
        $atStart = $this->db->fetchValue('SELECT `price` FROM `nx_product_price_history` WHERE `product_id` = ? AND ' . $cycleSql . ' AND `recorded_at` <= ? ORDER BY `recorded_at` DESC, `id` DESC LIMIT 1', [$id, ...$cycleParams, $since]);
        $within = $this->db->fetchValue('SELECT MIN(`price`) FROM `nx_product_price_history` WHERE `product_id` = ? AND ' . $cycleSql . ' AND `recorded_at` > ? AND `recorded_at` <= ?', [$id, ...$cycleParams, $since, $moment]);
        $prices = array_map('intval', array_filter([$atStart, $within], static fn (mixed $p): bool => $p !== null));

        return $prices !== [] ? min($prices) : null;
    }

    /**
     * The recorded list prices of several products in one query (instead of
     * lowestPriceBefore() per product and billing cycle): product ID =>
     * cycle ('' = the product's own billing cycle) => rows in recording order.
     *
     * @param list<int> $ids
     * @return array<int, array<string, list<array{price: int, recorded_at: string}>>>
     */
    public function priceHistories(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $histories = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->db->fetchAll(
                'SELECT `product_id`, `billing_cycle`, `price`, `recorded_at` FROM `nx_product_price_history` WHERE `product_id` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') ORDER BY `product_id`, `recorded_at`, `id`',
                $chunk,
            );
            foreach ($rows as $row) {
                $histories[(int) $row['product_id']][(string) ($row['billing_cycle'] ?? '')][] = ['price' => (int) $row['price'], 'recorded_at' => (string) $row['recorded_at']];
            }
        }

        return $histories;
    }

    /**
     * lowestPriceBefore() on rows of priceHistories() (same result, no
     * query): the price valid at the start of the window and every price
     * recorded within it.
     *
     * @param list<array{price: int, recorded_at: string}> $history rows of one product and cycle in recording order
     */
    public static function lowestInHistory(array $history, string $moment, int $days = 30): ?int
    {
        $since = (new \DateTimeImmutable($moment, new \DateTimeZone('UTC')))->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
        $moment = (new \DateTimeImmutable($moment, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $atStart = null;
        $within = null;
        foreach ($history as $row) {
            if ($row['recorded_at'] <= $since) {
                $atStart = $row['price']; // the last one recorded up to the start (recording order)
            } elseif ($row['recorded_at'] <= $moment) {
                $within = $within === null ? $row['price'] : min($within, $row['price']);
            }
        }
        $prices = array_values(array_filter([$atStart, $within], static fn (?int $p): bool => $p !== null));

        return $prices !== [] ? min($prices) : null;
    }

    /**
     * Products for the public website: active, visible, not archived, not
     * reserved for a customer group and of no game or an active one – sold-out ones
     * included (shown as sold out).
     *
     * @return list<array<string, mixed>>
     */
    public function publicListing(): array
    {
        return array_map(
            fn (array $row): array => (array) $this->decode($row),
            $this->db->fetchAll('SELECT p.* FROM `nx_products` p WHERE p.`is_active` = 1 AND p.`is_visible` = 1 AND p.`customer_group_id` IS NULL AND ' . self::NOT_ARCHIVED . ' AND ' . self::GAME_ACTIVE . ' ORDER BY p.`category`, p.`sort_order`, p.`price`'),
        );
    }

    private function recordPrice(int $id, int $price, string $at): void
    {
        $this->db->insert('nx_product_price_history', ['product_id' => $id, 'price' => $price, 'recorded_at' => $at]);
    }

    /**
     * Records the list price of every additional billing cycle whose price
     * changed (new cycle, other discount, other product price), so the
     * previous lowest price of a cycle is known (§ 11 PAngV).
     */
    private function recordCyclePrices(int $id, string $at): void
    {
        $product = $this->find($id);
        if ($product === null) {
            return;
        }
        foreach (array_keys(ProductPricing::cycles($product)) as $cycle) {
            if ($cycle === (string) $product['billing_cycle']) {
                continue;
            }
            $price = ProductPricing::cyclePrice($product, $cycle);
            $last = $this->db->fetchValue('SELECT `price` FROM `nx_product_price_history` WHERE `product_id` = ? AND `billing_cycle` = ? ORDER BY `recorded_at` DESC, `id` DESC LIMIT 1', [$id, $cycle]);
            if ($last === null || (int) $last !== $price) {
                $this->db->insert('nx_product_price_history', ['product_id' => $id, 'price' => $price, 'billing_cycle' => $cycle, 'recorded_at' => $at]);
            }
        }
    }

    public function slugExists(string $slug, int $exceptId = 0): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_products` WHERE `slug` = ? AND `id` <> ?', [$slug, $exceptId]) > 0;
    }

    /**
     * Atomically reserves one unit of stock. Returns false when sold out.
     */
    public function reserveStock(int $id): bool
    {
        $affected = $this->db->run(
            'UPDATE `nx_products` SET `stock` = `stock` - 1 WHERE `id` = ? AND `stock` IS NOT NULL AND `stock` > 0',
            [$id],
        )->rowCount();
        if ($affected === 1) {
            return true;
        }

        return $this->db->fetchValue('SELECT `stock` FROM `nx_products` WHERE `id` = ?', [$id]) === null;
    }

    public function releaseStock(int $id): void
    {
        $this->db->run('UPDATE `nx_products` SET `stock` = `stock` + 1 WHERE `id` = ? AND `stock` IS NOT NULL', [$id]);
    }

    public function countActive(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_products` WHERE `is_active` = 1 AND `archived_at` IS NULL');
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function filter(array $data): array
    {
        $data = array_intersect_key($data, array_flip(self::WRITABLE));
        if (isset($data['provisioning_config']) && is_array($data['provisioning_config'])) {
            $data['provisioning_config'] = json_encode($data['provisioning_config'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('billing_cycles', $data) && is_array($data['billing_cycles'])) {
            $data['billing_cycles'] = $data['billing_cycles'] !== [] ? json_encode(array_map('intval', $data['billing_cycles']), JSON_THROW_ON_ERROR) : null;
        }

        return $data;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    private function decode(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $config = json_decode((string) ($row['provisioning_config'] ?? ''), true);
        $row['provisioning_config'] = is_array($config) ? $config : [];
        // Additional billing cycles: cycle => discount in basis points.
        $cycles = json_decode((string) ($row['billing_cycles'] ?? ''), true);
        $row['billing_cycles'] = is_array($cycles) ? array_map('intval', array_filter($cycles, 'is_numeric')) : [];

        return $row;
    }
}
