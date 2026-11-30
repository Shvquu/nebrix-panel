<?php

declare(strict_types=1);

namespace Nebrix\Website;

use DateTimeImmutable;
use Nebrix\Cache\CacheStore;
use Nebrix\Core\Clock;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Settings\SettingsRepository;

/**
 * Cache of the prepared website catalog (products with consumer prices,
 * promotions and sales with the previous lowest price, games, running
 * sales) – the part of every website page that needed dozens of queries.
 *
 * Correctness before speed – a cached page never shows a price that is no
 * longer valid (§ 11 PAngV, offers to consumers):
 *
 * - **Self-validating**: every request computes a fingerprint of the data
 *   the catalog is built from with ONE aggregate query – a checksum over
 *   every catalog column of nx_products (price, stock, promotion, visibility,
 *   game, texts, …), nx_games, nx_game_variants (server software), nx_sales
 *   and the price history – plus the
 *   settings that change prices (small business, first-period cap) and the
 *   code version. Any change (admin forms, orders taking the last unit of
 *   stock, imports, direct SQL) gives another fingerprint, so the entry is
 *   rebuilt by the next request. No write path has to remember to
 *   invalidate anything.
 * - **Time boundaries**: an entry expires at the next moment a promotion or
 *   sale starts or ends, or an old price leaves the 30-day window of a
 *   previous price (TTL ≤ time to the next boundary), and after
 *   performance.catalog_cache_seconds at the latest.
 * - The entry is built inside a read transaction whose first statement is
 *   the fingerprint, so data and fingerprint come from the same snapshot.
 * - Only what the website shows is cached; orders, invoices and renewals
 *   always calculate live (OrderService).
 */
class CatalogCache
{
    public const KEY = 'website-catalog';

    /** Bump when the shape of the cached data changes. */
    private const FORMAT = 2;

    /** nx_products columns the catalog reads (all of them are part of the fingerprint). */
    private const PRODUCT_COLUMNS = ['id', 'category', 'name', 'slug', 'description', 'features', 'price', 'setup_fee', 'currency', 'billing_cycle', 'billing_cycles',
        'tax_rate_bp', 'stock', 'is_visible', 'is_active', 'provisioning_config', 'customer_group_id', 'website_line', 'game_id', 'integration_id', 'promo_bp', 'promo_starts_at',
        'promo_ends_at', 'sort_order', 'archived_at', 'updated_at'];

    private const GAME_COLUMNS = ['id', 'slug', 'name', 'short_description', 'description', 'image', 'sort_order', 'is_active', 'min_memory_mb', 'min_disk_mb',
        'min_cpu_percent', 'updated_at'];

    /** Server software of the games (select on the game pages and package cards). */
    private const VARIANT_COLUMNS = ['id', 'game_id', 'integration_id', 'egg_id', 'name', 'description', 'min_memory_mb', 'sort', 'is_default', 'active', 'available', 'updated_at'];

    private const SALE_COLUMNS = ['id', 'name', 'banner_text', 'discount_bp', 'permanent', 'scope', 'categories', 'product_ids', 'starts_at', 'ends_at', 'show_banner',
        'is_active', 'updated_at'];

    /** Hits and rebuilds of this process (shown in Admin → Performance for the current request only). */
    private int $hits = 0;

    private int $builds = 0;

    public function __construct(
        private readonly CacheStore $store,
        private readonly Connection $db,
        private readonly SettingsRepository $settings,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /** Lifetime of an entry in seconds; 0 = the cache is off. */
    public function ttl(): int
    {
        return $this->store->driver() === 'none' ? 0 : max(0, min(3600, $this->settings->int('performance.catalog_cache_seconds')));
    }

    /**
     * The catalog data from the cache, or built by $build and stored.
     *
     * @param callable(DateTimeImmutable): array{data: array<string, mixed>, changes_at: string|null} $build builds the data for a moment;
     *        changes_at = the next moment the result changes by time alone (UTC, Y-m-d H:i:s)
     * @return array<string, mixed>
     */
    public function remember(callable $build): array
    {
        $ttl = $this->ttl();
        if ($ttl === 0) {
            return $build($this->clock->now())['data'];
        }
        $now = $this->clock->now();
        $fingerprint = $this->fingerprint();
        $entry = $this->store->get(self::KEY);
        if ($entry !== null && ($entry['fingerprint'] ?? null) === $fingerprint && is_int($entry['expires'] ?? null) && $now->getTimestamp() < $entry['expires'] && is_array($entry['data'] ?? null)) {
            $this->hits++;

            return $entry['data'];
        }

        // Data and fingerprint from one consistent snapshot of the database.
        [$fingerprint, $built] = $this->db->transaction(fn (): array => [$this->fingerprint(), $build($now)]);
        $this->builds++;
        $expires = $now->getTimestamp() + $ttl;
        if ($built['changes_at'] !== null) {
            $expires = min($expires, (new DateTimeImmutable($built['changes_at'], new \DateTimeZone('UTC')))->getTimestamp());
        }
        if ($expires > $now->getTimestamp()) {
            $this->store->put(self::KEY, ['fingerprint' => $fingerprint, 'expires' => $expires, 'built_at' => $now->format('Y-m-d H:i:s'), 'data' => $built['data']], $expires - $now->getTimestamp());
        }

        return $built['data'];
    }

    /** Drops the entry (Admin → Performance "Clear cache"); the next request rebuilds it. */
    public function forget(): void
    {
        $this->store->forget(self::KEY);
    }

    /**
     * State of the stored entry for the admin page.
     *
     * @return array{driver: string, ttl: int, cached: bool, current: bool, built_at: string|null, expires_at: string|null}
     */
    public function status(): array
    {
        $entry = $this->ttl() > 0 ? $this->store->get(self::KEY) : null;
        $expires = is_int($entry['expires'] ?? null) ? $entry['expires'] : null;

        return [
            'driver' => $this->store->driver(),
            'ttl' => $this->ttl(),
            'cached' => $entry !== null,
            'current' => $entry !== null && ($entry['fingerprint'] ?? null) === $this->fingerprint() && $expires !== null && $this->clock->now()->getTimestamp() < $expires,
            'built_at' => is_string($entry['built_at'] ?? null) ? $entry['built_at'] : null,
            'expires_at' => $expires !== null ? gmdate('Y-m-d H:i:s', $expires) : null,
        ];
    }

    /**
     * @return array{hits: int, builds: int}
     */
    public function counters(): array
    {
        return ['hits' => $this->hits, 'builds' => $this->builds];
    }

    /**
     * Checksum of everything the catalog is built from (one query).
     */
    public function fingerprint(): string
    {
        $row = $this->db->fetchOne(
            'SELECT (' . self::checksum('nx_products', self::PRODUCT_COLUMNS) . ') AS `products`, ('
            . self::checksum('nx_games', self::GAME_COLUMNS) . ') AS `games`, ('
            . self::checksum('nx_game_variants', self::VARIANT_COLUMNS) . ') AS `variants`, ('
            . self::checksum('nx_sales', self::SALE_COLUMNS) . ') AS `sales`, '
            . "(SELECT CONCAT_WS('.', COUNT(*), IFNULL(MAX(`id`), 0)) FROM `nx_product_price_history`) AS `history`",
        );

        return hash('sha256', (string) json_encode([
            self::FORMAT,
            $this->config->string('app.version'),
            self::codeVersion(),
            $this->settings->bool('tax.small_business'),
            $this->settings->int('orders.first_period_discount_cap_months'),
            $row,
        ]));
    }

    /**
     * Row count plus XOR and sum of a CRC32 per row over the given columns
     * (NULL marked, so NULL and '' or shifted values never look the same).
     *
     * @param list<string> $columns
     */
    private static function checksum(string $table, array $columns): string
    {
        $fields = implode(', ', array_map(static fn (string $column): string => 'IFNULL(`' . $column . '`, CHAR(0))', $columns));

        return "SELECT CONCAT_WS('.', COUNT(*), IFNULL(BIT_XOR(`c`), 0), IFNULL(SUM(`c`), 0)) FROM (SELECT CRC32(CONCAT_WS('|', {$fields})) AS `c` FROM `{$table}`) AS `t`";
    }

    /** Changes with every deployment of the catalog code (the cached data has its shape). */
    private static function codeVersion(): string
    {
        $parts = [];
        foreach ([__DIR__ . '/WebsiteCatalog.php', __DIR__ . '/../Catalog/ProductPricing.php'] as $file) {
            $parts[] = (int) @filemtime($file) . ':' . (int) @filesize($file);
        }

        return implode('/', $parts);
    }
}
