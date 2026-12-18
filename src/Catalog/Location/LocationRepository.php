<?php

declare(strict_types=1);

namespace Nebrix\Catalog\Location;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Locations (data centres) and the locations each product is offered in.
 */
class LocationRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Every location with the number of products and services using it.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT l.*,
                (SELECT COUNT(*) FROM `nx_product_locations` pl WHERE pl.`location_id` = l.`id`) AS `product_count`,
                (SELECT COUNT(*) FROM `nx_services` s WHERE s.`location_id` = l.`id` AND s.`status` NOT IN (\'terminated\', \'cancelled\')) AS `service_count`
            FROM `nx_locations` l ORDER BY l.`sort_order`, l.`name`, l.`id`');
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_locations` WHERE `id` = ?', [$id]);
    }

    public function codeExists(string $code, int $exceptId = 0): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_locations` WHERE `code` = ? AND `id` <> ?', [$code, $exceptId]) > 0;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        $now = $this->clock->nowString();

        return $this->db->insert('nx_locations', self::writable($data) + ['created_at' => $now, 'updated_at' => $now]);
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        $this->db->update('nx_locations', self::writable($data) + ['updated_at' => $this->clock->nowString()], ['id' => $id]);
    }

    /** Whether products offer the location (it can then only be deactivated). */
    public function inUse(int $id): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_product_locations` WHERE `location_id` = ?', [$id]) > 0;
    }

    /** Deletes an unused location; orders and services keep its name. */
    public function delete(int $id): void
    {
        $this->db->delete('nx_locations', ['id' => $id]);
    }

    /**
     * Locations of one product (assignment and location data), in the
     * order the customer sees them.
     *
     * @return list<array<string, mixed>>
     */
    public function forProduct(int $productId, bool $orderableOnly): array
    {
        $rows = $this->db->fetchAll('SELECT l.*, pl.`product_id`, pl.`integration_id` AS `offer_integration_id`, pl.`provisioning_config` AS `offer_config`,
                pl.`is_active` AS `offer_active`, pl.`sort_order` AS `offer_sort`
            FROM `nx_product_locations` pl JOIN `nx_locations` l ON l.`id` = pl.`location_id`
            WHERE pl.`product_id` = ?' . ($orderableOnly ? ' AND pl.`is_active` = 1 AND l.`is_active` = 1' : '') . '
            ORDER BY pl.`sort_order`, l.`sort_order`, l.`name`, l.`id`', [$productId]);

        return array_map(self::decode(...), $rows);
    }

    /**
     * Orderable locations of every product (one query for a product list).
     *
     * @return array<int, list<array<string, mixed>>> product ID => locations
     */
    public function orderableByProduct(): array
    {
        $grouped = [];
        foreach ($this->db->fetchAll('SELECT l.*, pl.`product_id`, pl.`integration_id` AS `offer_integration_id`, pl.`provisioning_config` AS `offer_config`,
                pl.`is_active` AS `offer_active`, pl.`sort_order` AS `offer_sort`
            FROM `nx_product_locations` pl JOIN `nx_locations` l ON l.`id` = pl.`location_id`
            WHERE pl.`is_active` = 1 AND l.`is_active` = 1
            ORDER BY pl.`product_id`, pl.`sort_order`, l.`sort_order`, l.`name`, l.`id`') as $row) {
            $grouped[(int) $row['product_id']][] = self::decode($row);
        }

        return $grouped;
    }

    /**
     * Replaces the locations of a product (saved by hand: the Pterodactyl
     * synchronisation leaves the product alone afterwards).
     *
     * @param list<array{location_id: int, integration_id: int|null, config: array<string, mixed>, is_active: bool, sort_order: int}> $offers
     */
    public function saveForProduct(int $productId, array $offers): void
    {
        $this->db->transaction(function () use ($productId, $offers): void {
            $now = $this->clock->nowString();
            $keep = array_map(static fn (array $offer): int => $offer['location_id'], $offers);
            if ($keep === []) {
                $this->db->run('DELETE FROM `nx_product_locations` WHERE `product_id` = ?', [$productId]);
            } else {
                $this->db->run('DELETE FROM `nx_product_locations` WHERE `product_id` = ? AND `location_id` NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . ')', [$productId, ...$keep]);
            }
            foreach ($offers as $offer) {
                $config = $offer['config'] !== [] ? json_encode($offer['config'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
                $this->db->run('INSERT INTO `nx_product_locations` (`product_id`, `location_id`, `integration_id`, `provisioning_config`, `is_active`, `sort_order`, `created_at`, `updated_at`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE `integration_id` = VALUES(`integration_id`), `provisioning_config` = VALUES(`provisioning_config`),
                        `is_active` = VALUES(`is_active`), `sort_order` = VALUES(`sort_order`), `is_auto` = 0, `updated_at` = VALUES(`updated_at`)', [
                    $productId, $offer['location_id'], $offer['integration_id'], $config, $offer['is_active'] ? 1 : 0, $offer['sort_order'], $now, $now,
                ]);
            }
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $config = json_decode((string) ($row['offer_config'] ?? ''), true);
        $row['offer_config'] = is_array($config) ? $config : [];
        $row['flag'] = Countries::flag((string) $row['country']);
        $row['country_name'] = Countries::name((string) $row['country']);

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function writable(array $data): array
    {
        return array_intersect_key($data, array_flip(['code', 'name', 'city', 'country', 'description', 'is_active', 'sort_order']));
    }
}
