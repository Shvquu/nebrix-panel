<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/*
 * Customer-defined labels of services (dashboard area): a nickname shown
 * instead of the product name, a color from a fixed palette and up to five
 * tags. One row per service, removed with the service. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_service_labels` (
            `service_id` BIGINT UNSIGNED NOT NULL,
            `nickname` VARCHAR(60) NULL,
            `color` VARCHAR(16) NULL COMMENT 'palette key (ServiceLabels::COLORS)',
            `tags` VARCHAR(400) NULL COMMENT 'JSON list of at most 5 tags',
            `updated_by` BIGINT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`service_id`),
            CONSTRAINT `fk_nx_service_labels_service` FOREIGN KEY (`service_id`) REFERENCES `nx_services` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_service_labels_user` FOREIGN KEY (`updated_by`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
