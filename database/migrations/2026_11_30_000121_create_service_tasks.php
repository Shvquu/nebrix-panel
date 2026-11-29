<?php

declare(strict_types=1);

use Nebrix\Database\Migration;
use Nebrix\Database\Connection;

/*
 * Long-running remote tasks the panel starts but does not otherwise track
 * (backups on Proxmox and Pterodactyl, backup restores on Pterodactyl).
 * The scheduler asks the remote system when they are finished; the live
 * status shows them as progress. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_service_tasks` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `service_id` BIGINT UNSIGNED NOT NULL,
            `kind` VARCHAR(30) NOT NULL COMMENT 'backup_create, backup_restore',
            `status` VARCHAR(12) NOT NULL DEFAULT 'running' COMMENT 'running, done, failed, expired',
            `requested_by` BIGINT UNSIGNED NULL,
            `checked_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            `finished_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            KEY `idx_nx_service_tasks_service` (`service_id`, `status`),
            KEY `idx_nx_service_tasks_status` (`status`, `created_at`),
            CONSTRAINT `fk_nx_service_tasks_service` FOREIGN KEY (`service_id`) REFERENCES `nx_services` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_service_tasks_user` FOREIGN KEY (`requested_by`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
