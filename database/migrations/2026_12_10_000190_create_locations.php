<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Locations (data centres) – DOCUMENTATION/LOCATIONS.md:
 *
 * - nx_locations: the data centres the shop offers (e.g. "Helsinki,
 *   Finland"), with their ISO country code.
 * - nx_product_locations: the locations a product can be ordered in. Each
 *   one can use another integration (e.g. a Proxmox cluster in Finland) and
 *   override placement values of the product's provisioning configuration
 *   (node, storage, Pterodactyl location, Hetzner data centre …). A product
 *   costs the same in every location.
 * - nx_order_items / nx_services: the location as ordered, with its name
 *   at that time (renaming a location later does not change orders,
 *   invoices or services).
 *
 * Additive only: products without locations are ordered as before.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->run("CREATE TABLE IF NOT EXISTS `nx_locations` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `code` VARCHAR(40) NOT NULL COMMENT 'short unique name, e.g. hel1',
            `name` VARCHAR(100) NOT NULL COMMENT 'shown to customers, e.g. Helsinki',
            `city` VARCHAR(100) NULL,
            `country` CHAR(2) NOT NULL COMMENT 'ISO 3166-1 alpha-2',
            `description` VARCHAR(500) NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `sort_order` INT NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_locations_code` (`code`)
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_product_locations` (
            `product_id` INT UNSIGNED NOT NULL,
            `location_id` INT UNSIGNED NOT NULL,
            `integration_id` INT UNSIGNED NULL COMMENT 'NULL = the product''s integration',
            `provisioning_config` JSON NULL COMMENT 'placement values merged over the product''s configuration',
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `sort_order` INT NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`product_id`, `location_id`),
            KEY `idx_nx_product_locations_location` (`location_id`),
            CONSTRAINT `fk_nx_product_locations_product` FOREIGN KEY (`product_id`) REFERENCES `nx_products` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_product_locations_location` FOREIGN KEY (`location_id`) REFERENCES `nx_locations` (`id`) ON DELETE RESTRICT,
            CONSTRAINT `fk_nx_product_locations_integration` FOREIGN KEY (`integration_id`) REFERENCES `nx_integrations` (`id`) ON DELETE SET NULL
        ) {$options}");

        $this->addColumn($db, 'nx_order_items', 'location_id', 'INT UNSIGNED NULL AFTER `game_variant_name`');
        $this->addColumn($db, 'nx_order_items', 'location_name', "VARCHAR(150) NULL COMMENT 'location when ordered' AFTER `location_id`");
        $this->addColumn($db, 'nx_services', 'location_id', 'INT UNSIGNED NULL AFTER `game_variant_name`');
        $this->addColumn($db, 'nx_services', 'location_name', "VARCHAR(150) NULL COMMENT 'location when ordered' AFTER `location_id`");

        $this->addForeignKey($db, 'nx_order_items', 'fk_nx_order_items_location', 'ALTER TABLE `nx_order_items` ADD CONSTRAINT `fk_nx_order_items_location` FOREIGN KEY (`location_id`) REFERENCES `nx_locations` (`id`) ON DELETE SET NULL');
        $this->addForeignKey($db, 'nx_services', 'fk_nx_services_location', 'ALTER TABLE `nx_services` ADD CONSTRAINT `fk_nx_services_location` FOREIGN KEY (`location_id`) REFERENCES `nx_locations` (`id`) ON DELETE SET NULL');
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

    private function addForeignKey(Connection $db, string $table, string $name, string $sql): void
    {
        $exists = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
            [$table, $name],
        );
        if ($exists === 0) {
            $db->run($sql);
        }
    }
};
