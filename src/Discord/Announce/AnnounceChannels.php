<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Settings\SettingsRepository;

/**
 * Where announcements go: channel, on/off switch and mentioned role per
 * kind (settings groups discord_announce and discord_status), and the
 * publishing through DiscordMessenger.
 *
 * A message mentions at most the one configured role – allowed_mentions
 * lists exactly that role, nothing else is ever resolved.
 */
final class AnnounceChannels
{
    public const CHANGELOG = 'changelog';
    public const BLOG = 'blog';
    public const ANNOUNCEMENT = 'announcement';
    public const STATUS_BOARD = 'status_board';
    public const STATUS_INCIDENT = 'status_incident';

    /** kind => [switch, channel, role] setting keys */
    private const KEYS = [
        self::CHANGELOG => ['discord_announce.changelog_enabled', 'discord_announce.changelog_channel', 'discord_announce.changelog_role'],
        self::BLOG => ['discord_announce.blog_enabled', 'discord_announce.blog_channel', 'discord_announce.blog_role'],
        self::ANNOUNCEMENT => [null, 'discord_announce.announcement_channel', 'discord_announce.announcement_role'],
        self::STATUS_BOARD => ['discord_status.enabled', 'discord_status.channel', null],
        self::STATUS_INCIDENT => ['discord_status.enabled', 'discord_status.channel', 'discord_status.incident_role'],
    ];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly DiscordMessenger $messenger,
        private readonly Connection $db,
    ) {
    }

    /** A bot token and a server are configured. */
    public function botReady(): bool
    {
        return $this->messenger->available();
    }

    /** Posting of the kind is switched on, a channel is set and the bot is configured. */
    public function enabled(string $kind): bool
    {
        $switch = self::KEYS[$kind][0] ?? null;

        return $this->messenger->available()
            && ($switch === null || $this->settings->bool($switch))
            && $this->channel($kind) !== null;
    }

    public function channel(string $kind): ?string
    {
        $key = self::KEYS[$kind][1] ?? null;

        return $key !== null ? $this->snowflake($this->settings->string($key)) : null;
    }

    public function role(string $kind): ?string
    {
        $key = self::KEYS[$kind][2] ?? null;

        return $key !== null ? $this->snowflake($this->settings->string($key)) : null;
    }

    /**
     * Content and allowed_mentions that mention exactly $roleId (or nobody).
     * The @everyone role (ID = server ID) is never mentioned.
     *
     * The content is always set (empty without a role): an edit without
     * "content" would keep an old mention in Discord.
     *
     * @return array{content: string, allowed_mentions: array{parse: list<string>, roles?: list<string>}}
     */
    public function mention(?string $roleId): array
    {
        $roleId = $this->snowflake((string) $roleId);
        if ($roleId === null || $roleId === $this->settings->string('discord.guild_id')) {
            return ['content' => '', 'allowed_mentions' => ['parse' => []]];
        }

        return ['content' => '<@&' . $roleId . '>', 'allowed_mentions' => ['parse' => [], 'roles' => [$roleId]]];
    }

    /**
     * Publishes the message in $channelId and removes copies of the same
     * record from other channels (after the channel setting changed).
     *
     * @param array<string, mixed> $message
     */
    public function publish(string $kind, string $ref, string $channelId, array $message): void
    {
        $this->messenger->publish($kind, $ref, $channelId, $message);
        foreach ($this->db->fetchAll("SELECT `channel_id` FROM `nx_discord_messages` WHERE `kind` = ? AND `ref` = ? AND `channel_id` <> ? AND `status` NOT IN ('deleting', 'deleted')", [$kind, $ref, $channelId]) as $row) {
            $this->messenger->remove($kind, $ref, (string) $row['channel_id']);
        }
    }

    /** Removes the message(s) of a record (no-op when it was never posted). */
    public function remove(string $kind, string $ref): void
    {
        $this->messenger->remove($kind, $ref);
    }

    /** The record has a message in Discord (or one on its way). */
    public function posted(string $kind, string $ref): bool
    {
        return $this->db->fetchValue("SELECT `id` FROM `nx_discord_messages` WHERE `kind` = ? AND `ref` = ? AND `status` NOT IN ('deleting', 'deleted') LIMIT 1", [$kind, $ref]) !== null;
    }

    /**
     * References of the records of a kind that have a message.
     *
     * @return list<string>
     */
    public function postedRefs(string $kind): array
    {
        return array_values(array_unique(array_map(
            'strval',
            array_column($this->db->fetchAll("SELECT `ref` FROM `nx_discord_messages` WHERE `kind` = ? AND `status` NOT IN ('deleting', 'deleted')", [$kind]), 'ref'),
        )));
    }

    /**
     * Status of the message of a record for the admin pages.
     *
     * @return array<string, mixed>|null
     */
    public function message(string $kind, string $ref): ?array
    {
        return $this->db->fetchOne("SELECT `channel_id`, `message_id`, `status`, `last_error`, `updated_at` FROM `nx_discord_messages` WHERE `kind` = ? AND `ref` = ? AND `status` <> 'deleted' ORDER BY `id` DESC LIMIT 1", [$kind, $ref]);
    }

    private function snowflake(string $id): ?string
    {
        $id = trim($id);

        return Interaction::isSnowflake($id) ? $id : null;
    }
}
