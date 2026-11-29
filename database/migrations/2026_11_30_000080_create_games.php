<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Game catalog for game servers (Pterodactyl): one row per game with its
 * website texts, cover image and Pterodactyl mapping (nest/egg, Docker
 * image, environment, minimum resources). Game server products may belong
 * to one game; order items and services keep the game and a snapshot of
 * its name. Additive only – existing products keep working without a game.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_games` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `slug` VARCHAR(60) NOT NULL COMMENT 'address /products/gameserver/{slug}',
            `name` VARCHAR(100) NOT NULL,
            `short_description` VARCHAR(300) NULL,
            `description` TEXT NULL COMMENT 'Markdown',
            `image` VARCHAR(64) NULL COMMENT 'file name in storage/uploads/games',
            `sort_order` INT NOT NULL DEFAULT 0,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `nest_id` INT UNSIGNED NULL COMMENT 'Pterodactyl 1.x only',
            `egg_id` INT UNSIGNED NULL,
            `docker_image` VARCHAR(255) NULL COMMENT 'empty = image of the egg',
            `environment` TEXT NULL COMMENT 'JSON object: default values of egg variables',
            `min_memory_mb` INT UNSIGNED NULL,
            `min_disk_mb` INT UNSIGNED NULL,
            `min_cpu_percent` INT UNSIGNED NULL COMMENT '100 = one core',
            `startup_notes` TEXT NULL COMMENT 'shown to customers on their game server',
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_games_slug` (`slug`),
            KEY `idx_nx_games_active` (`is_active`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->addColumn($db, 'nx_products', 'game_id', "INT UNSIGNED NULL COMMENT 'game of a game server product (nx_games)' AFTER `website_line`");
        $this->addColumn($db, 'nx_order_items', 'game_id', 'INT UNSIGNED NULL AFTER `product_id`');
        $this->addColumn($db, 'nx_order_items', 'game_name', "VARCHAR(100) NULL COMMENT 'name of the game when ordered' AFTER `game_id`");
        $this->addColumn($db, 'nx_services', 'game_id', 'INT UNSIGNED NULL AFTER `product_id`');
        $this->addColumn($db, 'nx_services', 'game_name', "VARCHAR(100) NULL COMMENT 'name of the game when ordered' AFTER `game_id`");

        $this->addForeignKey($db, 'nx_products', 'fk_nx_products_game', 'ALTER TABLE `nx_products` ADD CONSTRAINT `fk_nx_products_game` FOREIGN KEY (`game_id`) REFERENCES `nx_games` (`id`) ON DELETE SET NULL');
        $this->addForeignKey($db, 'nx_order_items', 'fk_nx_order_items_game', 'ALTER TABLE `nx_order_items` ADD CONSTRAINT `fk_nx_order_items_game` FOREIGN KEY (`game_id`) REFERENCES `nx_games` (`id`) ON DELETE SET NULL');
        $this->addForeignKey($db, 'nx_services', 'fk_nx_services_game', 'ALTER TABLE `nx_services` ADD CONSTRAINT `fk_nx_services_game` FOREIGN KEY (`game_id`) REFERENCES `nx_games` (`id`) ON DELETE SET NULL');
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
