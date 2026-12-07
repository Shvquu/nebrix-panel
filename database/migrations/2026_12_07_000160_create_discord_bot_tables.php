<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Discord bot (DOCUMENTATION/DISCORD.md):
 *
 * - nx_discord_messages: every message the bot keeps in a channel (news,
 *   changelog, status board, panels for tickets, giveaways and roles). One
 *   row per (kind, ref, channel); the queue job posts it the first time and
 *   edits it afterwards, so a message is never posted twice.
 * - nx_discord_interactions: IDs of interactions already answered (replay
 *   protection of the signed interactions endpoint), pruned after a day.
 * - nx_discord_state: small key/value state of the gateway worker
 *   (connection, last heartbeat, last error) and of the command registration,
 *   shown in Admin → Discord.
 * - Permission "discord.manage" for the admin role.
 *
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_messages` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `kind` VARCHAR(40) NOT NULL COMMENT 'news, changelog, status_board, ticket_panel, giveaway, role_panel, …',
            `ref` VARCHAR(64) NOT NULL COMMENT 'ID of the source record within the kind',
            `channel_id` VARCHAR(20) NOT NULL,
            `message_id` VARCHAR(20) NULL COMMENT 'set once Discord accepted the message',
            `payload` MEDIUMTEXT NOT NULL COMMENT 'message JSON (content, embeds, components) to post or edit to',
            `payload_hash` CHAR(64) NOT NULL,
            `sent_hash` CHAR(64) NULL COMMENT 'hash of the payload Discord has',
            `revision` INT UNSIGNED NOT NULL DEFAULT 1,
            `status` VARCHAR(12) NOT NULL DEFAULT 'pending' COMMENT 'pending, sent, failed, deleting, deleted',
            `last_error` VARCHAR(500) NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_discord_messages_ref` (`kind`, `ref`, `channel_id`),
            KEY `idx_nx_discord_messages_message` (`message_id`),
            KEY `idx_nx_discord_messages_status` (`status`, `updated_at`)
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_interactions` (
            `id` VARCHAR(20) NOT NULL,
            `received_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_nx_discord_interactions_received` (`received_at`)
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_state` (
            `name` VARCHAR(60) NOT NULL,
            `value` VARCHAR(500) NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`name`)
        ) {$options}");

        $role = $db->fetchValue("SELECT `id` FROM `nx_roles` WHERE `slug` = 'admin'");
        if ($role !== null) {
            $db->run('INSERT IGNORE INTO `nx_role_permissions` (`role_id`, `permission`) VALUES (?, ?)', [(int) $role, 'discord.manage']);
        }
    }
};
