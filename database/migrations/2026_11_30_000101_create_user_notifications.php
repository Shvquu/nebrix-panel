<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * In-app notification center (bell in the customer and admin top bars):
 * one row per recipient with the type, the English source text and its
 * placeholders (translated when shown, in the reader's language), a
 * same-origin link and the read time. The cursors remember how far the
 * scheduler has collected events without e-mails (new tickets, fraud
 * review, add-ons to set up, accepted team invitations). Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->run("CREATE TABLE IF NOT EXISTS `nx_user_notifications` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` BIGINT UNSIGNED NOT NULL,
            `audience` VARCHAR(10) NOT NULL DEFAULT 'customer' COMMENT 'customer (customer area) | staff (administration)',
            `type` VARCHAR(40) NOT NULL,
            `title_key` VARCHAR(190) NOT NULL COMMENT 'English source text, translated when shown',
            `params` TEXT NULL COMMENT 'JSON placeholders of title_key',
            `link` VARCHAR(255) NULL COMMENT 'same-origin path',
            `dedupe_key` CHAR(64) NULL COMMENT 'SHA-256 of the event key (one notification per recipient and event)',
            `read_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_user_notifications_dedupe` (`user_id`, `dedupe_key`),
            KEY `idx_nx_user_notifications_feed` (`user_id`, `audience`, `id`),
            KEY `idx_nx_user_notifications_unread` (`user_id`, `audience`, `read_at`),
            KEY `idx_nx_user_notifications_created` (`created_at`),
            CONSTRAINT `fk_nx_user_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `nx_users` (`id`) ON DELETE CASCADE
        ) $options");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_notification_cursors` (
            `name` VARCHAR(40) NOT NULL,
            `value` VARCHAR(40) NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`name`)
        ) $options");
    }
};
