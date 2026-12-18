<?php

declare(strict_types=1);

namespace Nebrix\Catalog\Location;

use Nebrix\Catalog\ProductCategory;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationType;
use Nebrix\Settings\SettingsRepository;
use Throwable;

/**
 * Game server locations straight from Pterodactyl (DOCUMENTATION/LOCATIONS.md):
 * every location of a Pterodactyl panel that has a node outside maintenance
 * mode becomes a location of the shop, and every game server product of that
 * panel offers it – without editing the products.
 *
 * - Locations are created once per panel location (integration_id +
 *   external_id). Name, country, description, order and "active" belong to
 *   the admin afterwards; the synchronisation never changes them again.
 * - Assignments it creates are marked is_auto and use the panel location
 *   as placement value (location_id). A location without usable nodes (or
 *   removed from Pterodactyl) is no longer offered; orders and services keep
 *   it.
 * - Products whose locations were saved by hand are left alone until staff
 *   switch them back to automatic (resumeAutomatic()).
 *
 * Off unless switched on (Admin → Sales → Locations); scheduler task
 * locations.pterodactyl (hourly) and the "Synchronise now" button.
 */
class PterodactylLocationSync
{
    public const SETTING = 'locations.pterodactyl_sync';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly IntegrationManager $integrations,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->bool(self::SETTING);
    }

    /**
     * Synchronises every enabled Pterodactyl panel (only while switched on).
     *
     * @return array{panels: int, created: int, offered: int, withdrawn: int, errors: list<string>}
     */
    public function run(): array
    {
        $result = ['panels' => 0, 'created' => 0, 'offered' => 0, 'withdrawn' => 0, 'errors' => []];
        if (!$this->enabled()) {
            return $result;
        }
        $ids = $this->db->fetchAll('SELECT `id`, `name` FROM `nx_integrations` WHERE `type` = ? AND `is_enabled` = 1 ORDER BY `id`', [IntegrationType::PTERODACTYL]);
        foreach ($ids as $row) {
            try {
                $one = $this->syncPanel((int) $row['id']);
            } catch (Throwable $exception) {
                // One unreachable panel must not stop the others; its offers stay as they are.
                $result['errors'][] = sprintf('%s: %s', (string) $row['name'], mb_substr($exception->getMessage(), 0, 200));
                continue;
            }
            $result['panels']++;
            $result['created'] += $one['created'];
            $result['offered'] += $one['offered'];
            $result['withdrawn'] += $one['withdrawn'];
        }

        return $result;
    }

    /**
     * @return array{created: int, offered: int, withdrawn: int}
     */
    public function syncPanel(int $integrationId): array
    {
        $client = $this->integrations->pterodactyl($this->integrations->get($integrationId));
        $usable = [];
        foreach ($client->nodes() as $node) {
            if (!(bool) ($node['maintenance_mode'] ?? false) && isset($node['location_id'])) {
                $usable[(int) $node['location_id']] = true;
            }
        }

        $created = 0;
        $available = []; // nx_locations.id => panel location ID
        foreach ($client->locations() as $remote) {
            $externalId = (int) ($remote['id'] ?? 0);
            if ($externalId <= 0) {
                continue;
            }
            $locationId = $this->db->fetchValue('SELECT `id` FROM `nx_locations` WHERE `integration_id` = ? AND `external_id` = ?', [$integrationId, $externalId]);
            if ($locationId === null || $locationId === false) {
                $locationId = $this->createLocation($integrationId, $externalId, (string) ($remote['short'] ?? ''), (string) ($remote['long'] ?? ''));
                $created++;
            }
            if (isset($usable[$externalId])) {
                $available[(int) $locationId] = $externalId;
            }
        }

        [$offered, $withdrawn] = $this->assign($integrationId, $available);

        return ['created' => $created, 'offered' => $offered, 'withdrawn' => $withdrawn];
    }

    /**
     * Puts the products' locations back under the synchronisation and
     * synchronises their panel.
     */
    public function resumeAutomatic(int $productId): void
    {
        $this->db->run('UPDATE `nx_product_locations` SET `is_auto` = 1 WHERE `product_id` = ?', [$productId]);
        $integrationId = $this->db->fetchValue('SELECT `integration_id` FROM `nx_products` WHERE `id` = ?', [$productId]);
        if (is_numeric($integrationId) && $this->enabled()) {
            $this->syncPanel((int) $integrationId);
        }
    }

    /** Whether a product's locations are kept by the synchronisation. */
    public function isAutomatic(int $productId): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_product_locations` WHERE `product_id` = ? AND `is_auto` = 0', [$productId]) === 0;
    }

    /**
     * @param array<int, int> $available nx_locations.id => panel location ID
     * @return array{0: int, 1: int} offers added or reactivated, offers withdrawn
     */
    private function assign(int $integrationId, array $available): array
    {
        $offered = 0;
        $withdrawn = 0;
        $products = $this->db->fetchAll('SELECT p.`id` FROM `nx_products` p
            WHERE p.`category` = ? AND p.`integration_id` = ? AND p.`archived_at` IS NULL
              AND NOT EXISTS (SELECT 1 FROM `nx_product_locations` pl WHERE pl.`product_id` = p.`id` AND pl.`is_auto` = 0)', [ProductCategory::MINECRAFT, $integrationId]);
        $sorts = [];
        foreach ($available === [] ? [] : $this->db->fetchAll('SELECT `id`, `sort_order` FROM `nx_locations` WHERE `id` IN (' . implode(',', array_map('intval', array_keys($available))) . ')') as $row) {
            $sorts[(int) $row['id']] = (int) $row['sort_order'];
        }
        $now = $this->clock->nowString();

        foreach ($products as $product) {
            $productId = (int) $product['id'];
            $this->db->transaction(function () use ($productId, $available, $sorts, $now, &$offered, &$withdrawn): void {
                $current = [];
                foreach ($this->db->fetchAll('SELECT `location_id`, `is_active`, `provisioning_config` FROM `nx_product_locations` WHERE `product_id` = ? FOR UPDATE', [$productId]) as $row) {
                    $current[(int) $row['location_id']] = $row;
                }
                foreach ($available as $locationId => $externalId) {
                    $config = json_encode(['location_id' => $externalId], JSON_THROW_ON_ERROR);
                    $row = $current[$locationId] ?? null;
                    if ($row !== null && (int) $row['is_active'] === 1 && json_decode((string) $row['provisioning_config'], true) === ['location_id' => $externalId]) {
                        continue;
                    }
                    $this->db->run('INSERT INTO `nx_product_locations` (`product_id`, `location_id`, `integration_id`, `provisioning_config`, `is_active`, `sort_order`, `is_auto`, `created_at`, `updated_at`)
                        VALUES (?, ?, NULL, ?, 1, ?, 1, ?, ?)
                        ON DUPLICATE KEY UPDATE `integration_id` = NULL, `provisioning_config` = VALUES(`provisioning_config`), `is_active` = 1, `updated_at` = VALUES(`updated_at`)',
                        [$productId, $locationId, $config, $sorts[$locationId] ?? 0, $now, $now]);
                    $offered++;
                }
                foreach ($current as $locationId => $row) {
                    if (!isset($available[$locationId]) && (int) $row['is_active'] === 1) {
                        // No longer offered; orders and services keep the location.
                        $this->db->run('UPDATE `nx_product_locations` SET `is_active` = 0, `updated_at` = ? WHERE `product_id` = ? AND `location_id` = ?', [$now, $productId, $locationId]);
                        $withdrawn++;
                    }
                }
            });
        }

        return [$offered, $withdrawn];
    }

    private function createLocation(int $integrationId, int $externalId, string $short, string $long): int
    {
        $short = trim($short);
        $long = trim($long);
        $name = mb_substr($long !== '' ? $long : ($short !== '' ? $short : 'Location ' . $externalId), 0, 100);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($short)), '-');
        $code = mb_substr('ptero' . $integrationId . '-' . ($slug !== '' ? $slug : (string) $externalId), 0, 40);
        if ((int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_locations` WHERE `code` = ?', [$code]) > 0) {
            $code = mb_substr($code, 0, 30) . '-' . $externalId;
        }
        $now = $this->clock->nowString();

        return $this->db->insert('nx_locations', [
            'code' => $code,
            'name' => $name,
            'city' => null,
            'country' => self::guessCountry($short),
            'description' => null,
            'is_active' => 1,
            'sort_order' => 0,
            'integration_id' => $integrationId,
            'external_id' => $externalId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** The country of a short code such as "de-fsn", "fi.hel" or "nl1"; DE when it names none. */
    public static function guessCountry(string $short): string
    {
        if (preg_match('/^([a-z]{2})(?:$|[^a-z])/i', trim($short), $match) === 1 && Countries::exists(strtoupper($match[1]))) {
            return strtoupper($match[1]);
        }

        return 'DE';
    }
}
