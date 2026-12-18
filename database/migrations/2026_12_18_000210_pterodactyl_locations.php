<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Locations taken over from Pterodactyl (DOCUMENTATION/LOCATIONS.md,
 * "Game server locations from Pterodactyl"):
 *
 * - nx_locations.integration_id / external_id: the Pterodactyl panel and
 *   its location ID a location was created from (NULL for own locations).
 * - nx_product_locations.is_auto: the assignment is kept by the
 *   synchronisation (game server products of that panel); assignments made
 *   by hand are never changed by it.
 *
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $this->addColumn($db, 'nx_locations', 'integration_id', "INT UNSIGNED NULL COMMENT 'Pterodactyl panel the location comes from' AFTER `sort_order`");
        $this->addColumn($db, 'nx_locations', 'external_id', "INT UNSIGNED NULL COMMENT 'location ID in that panel' AFTER `integration_id`");
        $this->addColumn($db, 'nx_product_locations', 'is_auto', "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'kept by the Pterodactyl synchronisation' AFTER `sort_order`");

        $exists = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_locations' AND INDEX_NAME = 'uniq_nx_locations_external'",
        );
        if ($exists === 0) {
            $db->run('ALTER TABLE `nx_locations` ADD UNIQUE KEY `uniq_nx_locations_external` (`integration_id`, `external_id`)');
        }
        $fk = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_locations' AND CONSTRAINT_NAME = 'fk_nx_locations_integration' AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
        );
        if ($fk === 0) {
            $db->run('ALTER TABLE `nx_locations` ADD CONSTRAINT `fk_nx_locations_integration` FOREIGN KEY (`integration_id`) REFERENCES `nx_integrations` (`id`) ON DELETE SET NULL');
        }
    }

    private function addColumn(Connection $db, string $table, string $column, string $definition): void
    {
        $exists = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column],
        );
        if ($exists === 0) {
            $db->run(sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $definition));
        }
    }
};
