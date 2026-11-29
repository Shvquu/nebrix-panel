<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * AI texts for staff: usage log (who, template, model, token counts, outcome
 * – no prompt or output text) and the permission "ai.use" for the built-in
 * administrator role. Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $db->run("CREATE TABLE IF NOT EXISTS `nx_ai_usage` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` BIGINT UNSIGNED NULL,
            `provider` VARCHAR(20) NOT NULL COMMENT 'openai',
            `template` VARCHAR(40) NOT NULL,
            `model` VARCHAR(64) NOT NULL,
            `status` VARCHAR(20) NOT NULL COMMENT 'pending, completed, unstructured, incomplete, refused, failed',
            `reserved_tokens` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'counted against the daily budget while pending',
            `input_tokens` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'as reported by the provider',
            `output_tokens` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'as reported by the provider, incl. reasoning',
            `request_id` VARCHAR(100) NULL COMMENT 'request ID of the provider (troubleshooting)',
            `created_at` DATETIME NOT NULL,
            `finished_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            KEY `idx_nx_ai_usage_created` (`created_at`),
            KEY `idx_nx_ai_usage_user` (`user_id`, `created_at`),
            CONSTRAINT `fk_nx_ai_usage_user` FOREIGN KEY (`user_id`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $role = $db->fetchValue('SELECT `id` FROM `nx_roles` WHERE `slug` = ?', ['admin']);
        if ($role !== null) {
            $db->run('INSERT IGNORE INTO `nx_role_permissions` (`role_id`, `permission`) VALUES (?, ?)', [(int) $role, 'ai.use']);
        }
    }
};
