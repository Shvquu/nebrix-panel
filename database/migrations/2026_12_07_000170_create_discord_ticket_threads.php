<?php

declare(strict_types=1);

use Nebrix\Database\Connection;
use Nebrix\Database\Migration;

/**
 * Support tickets in Discord (DOCUMENTATION/DISCORD.md, section "Tickets"):
 *
 * - nx_discord_ticket_threads: the private thread of a ticket opened in
 *   Discord (one per ticket, one ticket per thread). The thread is created
 *   by a queue job, so thread_id stays empty until Discord accepted it.
 *   interaction_token is the short-lived (15 minutes) token of the "open a
 *   ticket" interaction, kept only until the job has updated the member's
 *   answer and then cleared. synced_message_id / synced_at: the last panel
 *   message mirrored into the thread.
 * - nx_discord_ticket_inbound: messages read from a ticket thread through
 *   the gateway (each Discord message is added to the ticket once and is
 *   not echoed back into the thread).
 *
 * Additive only.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_ticket_threads` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ticket_id` BIGINT UNSIGNED NOT NULL,
            `thread_id` VARCHAR(20) NULL COMMENT 'set once Discord created the private thread',
            `channel_id` VARCHAR(20) NOT NULL COMMENT 'parent text channel of the thread',
            `discord_user_id` VARCHAR(20) NOT NULL COMMENT 'member who opened the ticket',
            `status` VARCHAR(12) NOT NULL DEFAULT 'pending' COMMENT 'pending, open, failed',
            `last_error` VARCHAR(500) NULL,
            `interaction_token` VARCHAR(500) NULL COMMENT 'valid 15 minutes, cleared after use',
            `synced_message_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `synced_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL,
            `closed_at` DATETIME NULL COMMENT 'thread archived and locked',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_nx_discord_ticket_threads_ticket` (`ticket_id`),
            UNIQUE KEY `uniq_nx_discord_ticket_threads_thread` (`thread_id`),
            KEY `idx_nx_discord_ticket_threads_status` (`status`, `closed_at`),
            CONSTRAINT `fk_nx_discord_ticket_threads_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `nx_tickets` (`id`) ON DELETE CASCADE
        ) {$options}");

        $db->run("CREATE TABLE IF NOT EXISTS `nx_discord_ticket_inbound` (
            `discord_message_id` VARCHAR(20) NOT NULL,
            `ticket_id` BIGINT UNSIGNED NOT NULL,
            `ticket_message_id` BIGINT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`discord_message_id`),
            KEY `idx_nx_discord_ticket_inbound_message` (`ticket_message_id`),
            CONSTRAINT `fk_nx_discord_ticket_inbound_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `nx_tickets` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_nx_discord_ticket_inbound_message` FOREIGN KEY (`ticket_message_id`) REFERENCES `nx_ticket_messages` (`id`) ON DELETE SET NULL
        ) {$options}");
    }
};
