<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Server software of a game (Admin → Games → "Server software"): the
 * Pterodactyl eggs a game offers (e.g. Vanilla, Paper, Forge for
 * Minecraft), loaded from the panel. Staff choose the eggs, a display
 * name, the Docker image and the loader of the mod installer per egg.
 * Eggs that disappear from Pterodactyl are marked unavailable, never
 * deleted. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_game_variants` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `game_id` INT UNSIGNED NOT NULL,
            `integration_id` INT UNSIGNED NULL COMMENT 'Pterodactyl integration the egg belongs to',
            `nest_id` INT UNSIGNED NULL COMMENT 'Pterodactyl 1.x only',
            `egg_id` INT UNSIGNED NOT NULL,
            `name` VARCHAR(100) NOT NULL COMMENT 'display name (customers)',
            `description` VARCHAR(300) NULL COMMENT 'short description (customers)',
            `docker_image` VARCHAR(255) NULL COMMENT 'one of the egg images; NULL = egg default',
            `mod_loader` VARCHAR(20) NULL COMMENT 'Modrinth loader of the mod installer; NULL = none',
            `min_memory_mb` INT UNSIGNED NULL,
            `sort` INT NOT NULL DEFAULT 0,
            `is_default` TINYINT(1) NOT NULL DEFAULT 0,
            `active` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'offered to customers',
            `available` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = the egg disappeared from Pterodactyl',
            `egg_name` VARCHAR(191) NULL COMMENT 'name in Pterodactyl (last sync)',
            `egg_description` TEXT NULL COMMENT 'description in Pterodactyl (last sync)',
            `egg_images` TEXT NULL COMMENT 'JSON object label => Docker image (last sync)',
            `synced_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_game_variants_egg` (`game_id`, `integration_id`, `egg_id`),
            KEY `idx_nx_game_variants_game` (`game_id`, `active`, `sort`),
            CONSTRAINT `fk_nx_game_variants_game` FOREIGN KEY (`game_id`) REFERENCES `nx_games` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_game_variants_integration` FOREIGN KEY (`integration_id`) REFERENCES `nx_integrations` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
