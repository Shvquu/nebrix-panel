<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Changelog and Discord announcements (DOCUMENTATION/DISCORD.md):
 *
 * - nx_changelog_entries: product/panel changelog (Marketing → Changelog,
 *   public at /changelog). Public when published and published_at has been
 *   reached – a date in the future schedules an entry.
 * - nx_discord_announcements: announcements staff post by hand in
 *   Admin → Discord → Announcements. The Discord message itself is a row of
 *   nx_discord_messages (kind "announcement", ref = ID).
 *
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->run("CREATE TABLE IF NOT EXISTS `nx_changelog_entries` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `version` VARCHAR(40) NULL,
            `title` VARCHAR(150) NOT NULL,
            `body` TEXT NOT NULL COMMENT 'Markdown (rendered safely, HTML is shown as text)',
            `category` VARCHAR(12) NOT NULL DEFAULT 'new' COMMENT 'new, improved, fixed, security',
            `status` VARCHAR(12) NOT NULL DEFAULT 'draft' COMMENT 'draft, published (public from published_at)',
            `published_at` DATETIME NULL COMMENT 'UTC; in the future = scheduled',
            `created_by` BIGINT UNSIGNED NULL,
            `updated_by` BIGINT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_nx_changelog_entries_public` (`status`, `published_at`)
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_announcements` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `channel_id` VARCHAR(20) NOT NULL,
            `title` VARCHAR(256) NOT NULL,
            `body` TEXT NOT NULL COMMENT 'Discord Markdown, max. 4000 characters',
            `color` INT UNSIGNED NULL COMMENT 'embed colour (RGB), NULL = brand colour',
            `role_id` VARCHAR(20) NULL COMMENT 'role mentioned with the announcement',
            `created_by` BIGINT UNSIGNED NULL,
            `updated_by` BIGINT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_nx_discord_announcements_created` (`created_at`)
        ) {$options}");
    }
};
