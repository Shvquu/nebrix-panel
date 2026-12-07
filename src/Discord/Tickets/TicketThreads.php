<?php

declare(strict_types=1);

namespace Nebrix\Discord\Tickets;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Settings\SettingsRepository;

/**
 * Settings of the Discord tickets and the ticket ↔ thread mapping
 * (nx_discord_ticket_threads). The ticket itself always lives in the panel.
 */
class TicketThreads
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly SettingsRepository $settings,
    ) {
    }

    /** Switched on, tickets enabled in the panel and the bot configured. */
    public function enabled(): bool
    {
        return $this->settings->bool('discord.tickets_enabled')
            && $this->settings->bool('system.tickets_enabled')
            && $this->settings->string('discord.bot_token') !== ''
            && $this->settings->string('discord.guild_id') !== '';
    }

    public function panelChannel(): string
    {
        return self::snowflakeOrEmpty($this->settings->string('discord.tickets_panel_channel'));
    }

    /** Parent channel of the private threads (the panel channel when not set). */
    public function threadChannel(): string
    {
        return self::snowflakeOrEmpty($this->settings->string('discord.tickets_thread_channel')) ?: $this->panelChannel();
    }

    public function staffRole(): string
    {
        return self::snowflakeOrEmpty($this->settings->string('discord.tickets_staff_role'));
    }

    public function logChannel(): string
    {
        return self::snowflakeOrEmpty($this->settings->string('discord.tickets_log_channel'));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forTicket(int $ticketId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_discord_ticket_threads` WHERE `ticket_id` = ?', [$ticketId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forThread(string $threadId): ?array
    {
        return Interaction::isSnowflake($threadId)
            ? $this->db->fetchOne('SELECT * FROM `nx_discord_ticket_threads` WHERE `thread_id` = ?', [$threadId])
            : null;
    }

    /**
     * Records a ticket opened in Discord; the thread follows from the job.
     */
    public function create(int $ticketId, string $channelId, string $discordUserId, ?string $interactionToken): int
    {
        return $this->db->insert('nx_discord_ticket_threads', [
            'ticket_id' => $ticketId,
            'channel_id' => $channelId,
            'discord_user_id' => $discordUserId,
            'status' => 'pending',
            'interaction_token' => $interactionToken,
            'created_at' => $this->clock->nowString(),
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $ticketId, array $values): void
    {
        $this->db->update('nx_discord_ticket_threads', $values, ['ticket_id' => $ticketId]);
    }

    /**
     * Interaction tokens are only valid for 15 minutes; older ones are of
     * no use and are removed.
     */
    public function pruneTokens(): int
    {
        return $this->db->run(
            'UPDATE `nx_discord_ticket_threads` SET `interaction_token` = NULL WHERE `interaction_token` IS NOT NULL AND `created_at` < ?',
            [$this->clock->now()->modify('-15 minutes')->format('Y-m-d H:i:s')],
        )->rowCount();
    }

    /**
     * Tickets whose thread is behind the panel (new messages, closed or
     * reopened since the last sync).
     *
     * @return list<int>
     */
    public function outOfSync(int $limit = 100): array
    {
        $rows = $this->db->fetchAll(
            "SELECT d.`ticket_id` FROM `nx_discord_ticket_threads` d JOIN `nx_tickets` t ON t.`id` = d.`ticket_id`
             WHERE d.`status` = 'open' AND (d.`synced_at` IS NULL OR t.`updated_at` > d.`synced_at`)
             ORDER BY t.`updated_at` LIMIT " . max(1, $limit),
        );

        return array_map(static fn (array $row): int => (int) $row['ticket_id'], $rows);
    }

    /**
     * Open threads whose Discord member is no longer the linked account of
     * the ticket owner (unlinked, linked to another account, blocked).
     *
     * @return list<int> ticket IDs
     */
    public function withUnlinkedMember(int $limit = 100): array
    {
        $rows = $this->db->fetchAll(
            "SELECT d.`ticket_id` FROM `nx_discord_ticket_threads` d
             JOIN `nx_tickets` t ON t.`id` = d.`ticket_id`
             LEFT JOIN `nx_discord_links` l ON l.`user_id` = t.`user_id` AND l.`discord_id` = d.`discord_user_id`
             LEFT JOIN `nx_users` u ON u.`id` = t.`user_id`
             WHERE d.`status` = 'open' AND (l.`user_id` IS NULL OR u.`status` IS NULL OR u.`status` <> 'active')
             ORDER BY d.`id` LIMIT " . max(1, $limit),
        );

        return array_map(static fn (array $row): int => (int) $row['ticket_id'], $rows);
    }

    /**
     * Admin → Discord → Tickets: counts and the latest tickets from Discord.
     *
     * @return array{open: int, total: int, failed: int, latest: list<array<string, mixed>>, failures: list<array<string, mixed>>}
     */
    public function overview(): array
    {
        $from = 'FROM `nx_discord_ticket_threads` d JOIN `nx_tickets` t ON t.`id` = d.`ticket_id`';

        return [
            'open' => (int) $this->db->fetchValue("SELECT COUNT(*) $from WHERE t.`status` <> 'closed'"),
            'total' => (int) $this->db->fetchValue("SELECT COUNT(*) $from"),
            'failed' => (int) $this->db->fetchValue("SELECT COUNT(*) $from WHERE d.`status` = 'failed'"),
            'latest' => $this->db->fetchAll("SELECT t.`id`, t.`subject`, t.`status`, t.`updated_at`, d.`status` AS `thread_status`, d.`thread_id` $from ORDER BY d.`id` DESC LIMIT 15"),
            'failures' => $this->db->fetchAll("SELECT t.`id`, t.`subject`, d.`last_error`, d.`created_at` $from WHERE d.`status` = 'failed' ORDER BY d.`id` DESC LIMIT 10"),
        ];
    }

    private static function snowflakeOrEmpty(string $id): string
    {
        return Interaction::isSnowflake($id) ? $id : '';
    }
}
