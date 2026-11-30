<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * The server software (game variant) a customer chose: order items and
 * services keep the variant and its name as ordered (like the game), so
 * renaming a variant later does not change orders, invoices or services.
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $this->addColumn($db, 'nx_order_items', 'game_variant_id', 'INT UNSIGNED NULL AFTER `game_name`');
        $this->addColumn($db, 'nx_order_items', 'game_variant_name', "VARCHAR(100) NULL COMMENT 'server software when ordered' AFTER `game_variant_id`");
        $this->addColumn($db, 'nx_services', 'game_variant_id', 'INT UNSIGNED NULL AFTER `game_name`');
        $this->addColumn($db, 'nx_services', 'game_variant_name', "VARCHAR(100) NULL COMMENT 'current server software' AFTER `game_variant_id`");

        $this->addForeignKey($db, 'nx_order_items', 'fk_nx_order_items_game_variant', 'ALTER TABLE `nx_order_items` ADD CONSTRAINT `fk_nx_order_items_game_variant` FOREIGN KEY (`game_variant_id`) REFERENCES `nx_game_variants` (`id`) ON DELETE SET NULL');
        $this->addForeignKey($db, 'nx_services', 'fk_nx_services_game_variant', 'ALTER TABLE `nx_services` ADD CONSTRAINT `fk_nx_services_game_variant` FOREIGN KEY (`game_variant_id`) REFERENCES `nx_game_variants` (`id`) ON DELETE SET NULL');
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
