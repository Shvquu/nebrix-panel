<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/*
 * Live status (server-sent events): one stream slot per user and browser tab
 * (the newest stream of a tab takes the slot over, the number of slots per
 * user is limited), and the last known power state of a service as seen by
 * the panel (service page, power actions, game server console). The stream
 * reads only these tables and the existing service/task tables – never the
 * remote APIs. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_live_streams` (
            `user_id` BIGINT UNSIGNED NOT NULL,
            `tab` VARCHAR(32) NOT NULL COMMENT 'random ID of the browser tab',
            `token` CHAR(32) NOT NULL COMMENT 'the stream that owns the slot',
            `expires_at` DATETIME NOT NULL,
            PRIMARY KEY (`user_id`, `tab`),
            KEY `idx_nx_live_streams_expires` (`expires_at`),
            CONSTRAINT `fk_nx_live_streams_user` FOREIGN KEY (`user_id`) REFERENCES `nx_users` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_service_live_state` (
            `service_id` BIGINT UNSIGNED NOT NULL,
            `power_state` VARCHAR(20) NOT NULL COMMENT 'online, offline, starting, stopping',
            `power_source` VARCHAR(20) NOT NULL COMMENT 'page, action, console',
            `power_checked_at` DATETIME NOT NULL,
            PRIMARY KEY (`service_id`),
            CONSTRAINT `fk_nx_service_live_state_service` FOREIGN KEY (`service_id`) REFERENCES `nx_services` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
