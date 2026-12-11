<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * WhatsApp posts (DOCUMENTATION/MARKETING.md): ready-to-post texts for the
 * provider's WhatsApp channel or community, prepared from status page
 * updates (maintenance, incidents), blog posts and changelog entries.
 * WhatsApp has no API for posting to channels, so staff copy the text and
 * mark it as posted.
 *
 * - nx_whatsapp_posts: one row per source record (unique source + ref);
 *   pending texts follow changes of their source, posted and skipped ones
 *   keep their text as a record of what was done.
 * - Permission "whatsapp.post" for the roles that publish these sources
 *   (status.manage or content.manage) – they may already publish the same
 *   texts on the status page or the website.
 *
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->run("CREATE TABLE IF NOT EXISTS `nx_whatsapp_posts` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `source` VARCHAR(20) NOT NULL COMMENT 'status, blog, changelog',
            `ref` VARCHAR(64) NOT NULL COMMENT 'ID of the source record (status update, blog post, changelog entry)',
            `title` VARCHAR(200) NOT NULL,
            `body` TEXT NOT NULL COMMENT 'text to post (WhatsApp formatting)',
            `status` VARCHAR(10) NOT NULL DEFAULT 'pending' COMMENT 'pending, posted, skipped',
            `handled_by` INT UNSIGNED NULL,
            `handled_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_whatsapp_posts_ref` (`source`, `ref`),
            KEY `idx_nx_whatsapp_posts_status` (`status`, `created_at`)
        ) {$options}");

        foreach ($db->fetchAll("SELECT DISTINCT `role_id` FROM `nx_role_permissions` WHERE `permission` IN ('status.manage', 'content.manage')") as $row) {
            $db->run('INSERT IGNORE INTO `nx_role_permissions` (`role_id`, `permission`) VALUES (?, ?)', [(int) $row['role_id'], 'whatsapp.post']);
        }
    }
};
