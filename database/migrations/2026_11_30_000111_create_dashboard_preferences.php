<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/*
 * Per-user layout of the customer dashboard: order of the widgets and the
 * hidden ones (JSON). No row = default layout. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_dashboard_preferences` (
            `user_id` BIGINT UNSIGNED NOT NULL,
            `layout` TEXT NULL COMMENT 'JSON: {\"order\": [widget IDs], \"hidden\": [widget IDs]}',
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`user_id`),
            CONSTRAINT `fk_nx_dashboard_preferences_user` FOREIGN KEY (`user_id`) REFERENCES `nx_users` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
