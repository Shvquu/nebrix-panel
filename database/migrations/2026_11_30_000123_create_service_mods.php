<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/*
 * One-click mod/plugin installer for Minecraft servers (Modrinth): per game
 * whether the installer is offered, the server's loader and the Minecraft
 * version to search for; the files the panel installed on a server. Only
 * these files can be removed through the panel. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'nx_games' AND COLUMN_NAME = 'mods_enabled'");
        if ($exists === 0) {
            $db->run("ALTER TABLE `nx_games`
                ADD COLUMN `mods_enabled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Minecraft: mod/plugin installer (Modrinth)' AFTER `query_port_offset`,
                ADD COLUMN `mod_loader` VARCHAR(20) NULL COMMENT 'paper, purpur, spigot, bukkit, folia, fabric, quilt, forge, neoforge' AFTER `mods_enabled`,
                ADD COLUMN `mod_game_version` VARCHAR(20) NULL COMMENT 'e.g. 1.21.1; empty = from the server variables' AFTER `mod_loader`");
        }

        $db->run("CREATE TABLE IF NOT EXISTS `nx_service_mods` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `service_id` BIGINT UNSIGNED NOT NULL,
            `project_id` VARCHAR(16) NOT NULL COMMENT 'Modrinth project ID',
            `project_slug` VARCHAR(64) NOT NULL,
            `title` VARCHAR(150) NOT NULL,
            `version_id` VARCHAR(16) NOT NULL COMMENT 'Modrinth version ID',
            `version_number` VARCHAR(64) NOT NULL,
            `directory` VARCHAR(10) NOT NULL COMMENT 'plugins or mods',
            `filename` VARCHAR(140) NOT NULL,
            `sha512` CHAR(128) NOT NULL,
            `size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `verified` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'SHA-512 checked by the panel (upload transfer)',
            `installed_by` BIGINT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_service_mods_file` (`service_id`, `directory`, `filename`),
            KEY `idx_nx_service_mods_project` (`service_id`, `project_id`),
            CONSTRAINT `fk_nx_service_mods_service` FOREIGN KEY (`service_id`) REFERENCES `nx_services` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_service_mods_user` FOREIGN KEY (`installed_by`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
