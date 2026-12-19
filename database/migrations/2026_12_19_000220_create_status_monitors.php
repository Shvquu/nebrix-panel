<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Automatic checks of the status page (DOCUMENTATION/ADMIN_GUIDE.md,
 * "Status page → Monitors"):
 *
 * - nx_status_monitors: a TCP port (host + port) checked every 1–5 minutes
 *   by the scheduler; its result sets the state of the linked component.
 * - nx_status_monitor_days: checks and successful checks per monitor and
 *   day (UTC) for the uptime bars of the public page (90 days kept).
 *
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->run("CREATE TABLE IF NOT EXISTS `nx_status_monitors` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `component_id` INT UNSIGNED NOT NULL,
            `name` VARCHAR(100) NOT NULL,
            `type` VARCHAR(10) NOT NULL DEFAULT 'tcp',
            `host` VARCHAR(253) NOT NULL,
            `port` SMALLINT UNSIGNED NOT NULL,
            `interval_minutes` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 to 5',
            `timeout_seconds` TINYINT UNSIGNED NOT NULL DEFAULT 5,
            `failure_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 2 COMMENT 'failed checks in a row before the monitor counts as down',
            `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
            `state` VARCHAR(10) NOT NULL DEFAULT 'pending' COMMENT 'pending, up, down',
            `consecutive_failures` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `last_checked_at` DATETIME NULL,
            `last_latency_ms` INT UNSIGNED NULL,
            `last_error` VARCHAR(255) NULL,
            `state_changed_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_nx_status_monitors_component` (`component_id`),
            KEY `idx_nx_status_monitors_due` (`is_enabled`, `last_checked_at`)
        ) $options");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_status_monitor_days` (
            `monitor_id` INT UNSIGNED NOT NULL,
            `day` DATE NOT NULL,
            `checks` INT UNSIGNED NOT NULL DEFAULT 0,
            `up_checks` INT UNSIGNED NOT NULL DEFAULT 0,
            `latency_ms_sum` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'sum over the successful checks',
            PRIMARY KEY (`monitor_id`, `day`),
            KEY `idx_nx_status_monitor_days_day` (`day`)
        ) $options");
    }
};
