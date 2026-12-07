<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Discord community features (DOCUMENTATION/DISCORD.md, "Giveaways" and
 * "Role panels"):
 *
 * - nx_discord_giveaways: giveaways with prize, channel, end, number of
 *   winners and entry requirement; status scheduled → running → ended
 *   (or cancelled). The draw is a conditional status change, so a giveaway
 *   is drawn exactly once.
 * - nx_discord_giveaway_entries: one entry per Discord user and giveaway.
 * - nx_discord_giveaway_winners: drawn winners per round (round 1 = draw,
 *   later rounds = rerolls); a replaced winner keeps the row with rerolled = 1.
 * - nx_discord_role_panels / nx_discord_role_panel_roles: self-service role
 *   panels (buttons, select menu or reactions) and their roles.
 * - nx_discord_role_checks: cached result of the role safety check (exists,
 *   not managed, below the bot, no dangerous permissions) for a few minutes,
 *   so a click does not cost an API call.
 *
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_giveaways` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title` VARCHAR(100) NOT NULL,
            `prize` VARCHAR(200) NOT NULL,
            `description` TEXT NULL,
            `channel_id` VARCHAR(20) NOT NULL,
            `winners_count` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 to 20',
            `starts_at` DATETIME NULL COMMENT 'NULL: started when created',
            `ends_at` DATETIME NOT NULL,
            `status` VARCHAR(12) NOT NULL DEFAULT 'running' COMMENT 'scheduled, running, ended, cancelled',
            `requirement` VARCHAR(20) NOT NULL DEFAULT 'none' COMMENT 'none, linked, active_service, role',
            `requirement_role_id` VARCHAR(20) NULL,
            `created_by` BIGINT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            `ended_at` DATETIME NULL,
            `message_synced_at` DATETIME NULL COMMENT 'last time the channel message was refreshed (entry counter throttle)',
            PRIMARY KEY (`id`),
            KEY `idx_nx_discord_giveaways_status` (`status`, `ends_at`),
            CONSTRAINT `fk_nx_discord_giveaways_creator` FOREIGN KEY (`created_by`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_giveaway_entries` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `giveaway_id` BIGINT UNSIGNED NOT NULL,
            `discord_user_id` VARCHAR(20) NOT NULL,
            `user_id` BIGINT UNSIGNED NULL COMMENT 'linked panel account when entering',
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_discord_giveaway_entries` (`giveaway_id`, `discord_user_id`),
            CONSTRAINT `fk_nx_discord_giveaway_entries_giveaway` FOREIGN KEY (`giveaway_id`) REFERENCES `nx_discord_giveaways` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_discord_giveaway_entries_user` FOREIGN KEY (`user_id`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_giveaway_winners` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `giveaway_id` BIGINT UNSIGNED NOT NULL,
            `discord_user_id` VARCHAR(20) NOT NULL,
            `user_id` BIGINT UNSIGNED NULL COMMENT 'linked panel account at the draw',
            `round` SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 = draw, 2+ = rerolls',
            `rerolled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = replaced by a later round',
            `drawn_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_discord_giveaway_winners` (`giveaway_id`, `discord_user_id`),
            CONSTRAINT `fk_nx_discord_giveaway_winners_giveaway` FOREIGN KEY (`giveaway_id`) REFERENCES `nx_discord_giveaways` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_discord_giveaway_winners_user` FOREIGN KEY (`user_id`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_role_panels` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `title` VARCHAR(100) NOT NULL,
            `description` TEXT NULL,
            `channel_id` VARCHAR(20) NOT NULL,
            `mode` VARCHAR(10) NOT NULL DEFAULT 'buttons' COMMENT 'buttons, select, reactions',
            `max_roles` TINYINT UNSIGNED NULL COMMENT 'select mode: most roles at once (NULL = all)',
            `unique_mode` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = only one role of the panel at a time',
            `created_by` BIGINT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            CONSTRAINT `fk_nx_discord_role_panels_creator` FOREIGN KEY (`created_by`) REFERENCES `nx_users` (`id`) ON DELETE SET NULL
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_role_panel_roles` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `panel_id` BIGINT UNSIGNED NOT NULL,
            `role_id` VARCHAR(20) NOT NULL,
            `label` VARCHAR(80) NOT NULL,
            `emoji` VARCHAR(80) NULL COMMENT 'unicode emoji or <:name:id> / <a:name:id>',
            `description` VARCHAR(100) NULL,
            `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_discord_role_panel_roles` (`panel_id`, `role_id`),
            CONSTRAINT `fk_nx_discord_role_panel_roles_panel` FOREIGN KEY (`panel_id`) REFERENCES `nx_discord_role_panels` (`id`) ON DELETE CASCADE
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_role_checks` (
            `role_id` VARCHAR(20) NOT NULL,
            `name` VARCHAR(100) NOT NULL DEFAULT '',
            `safe` TINYINT(1) NOT NULL DEFAULT 0,
            `reason` VARCHAR(20) NULL COMMENT 'unknown, everyone, managed, above_bot, dangerous',
            `checked_at` DATETIME NOT NULL,
            PRIMARY KEY (`role_id`)
        ) {$options}");
    }
};
