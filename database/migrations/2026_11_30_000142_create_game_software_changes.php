<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Changes of the server software of a game server ("Change software"): the
 * requested variant, who asked for it and how far it got (queued →
 * applying → reinstalling → done/failed). The job changes the egg of the
 * Pterodactyl server and reinstalls it; the live status follows the
 * reinstall. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_game_software_changes` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `service_id` BIGINT UNSIGNED NOT NULL,
            `from_variant_id` INT UNSIGNED NULL,
            `to_variant_id` INT UNSIGNED NULL,
            `from_name` VARCHAR(100) NULL,
            `to_name` VARCHAR(100) NOT NULL,
            `status` VARCHAR(12) NOT NULL DEFAULT 'queued' COMMENT 'queued, applying, reinstalling, done, failed',
            `requested_by` BIGINT UNSIGNED NULL,
            `by_staff` TINYINT(1) NOT NULL DEFAULT 0,
            `error` VARCHAR(500) NULL COMMENT 'for staff; customers see a generic text',
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            `finished_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            KEY `idx_nx_game_software_changes_service` (`service_id`, `status`),
            CONSTRAINT `fk_nx_game_software_changes_service` FOREIGN KEY (`service_id`) REFERENCES `nx_services` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_game_software_changes_from` FOREIGN KEY (`from_variant_id`) REFERENCES `nx_game_variants` (`id`) ON DELETE SET NULL,
            CONSTRAINT `fk_nx_game_software_changes_to` FOREIGN KEY (`to_variant_id`) REFERENCES `nx_game_variants` (`id`) ON DELETE SET NULL,
            CONSTRAINT `fk_nx_game_software_changes_user` FOREIGN KEY (`requested_by`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
