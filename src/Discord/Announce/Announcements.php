<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Integration\Discord\DiscordClient;

/**
 * Announcements staff write in Admin → Discord → Announcements
 * (nx_discord_announcements). Each one is a message of kind "announcement"
 * (ref = ID): saving posts or edits it, deleting removes it from Discord.
 *
 * The text is Discord Markdown written for Discord by staff with
 * discord.manage; it can never ping anybody except the one role chosen in
 * the form (allowed_mentions).
 */
final class Announcements
{
    public const TITLE_MAX = 256;
    public const TEXT_MAX = 4000;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly AnnounceChannels $channels,
        private readonly BotContext $context,
    ) {
    }

    /**
     * Newest first, with the state of the Discord message.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function all(int $page, int $perPage = 25): array
    {
        $rows = $this->db->fetchAll(
            "SELECT a.*, m.`status` AS message_status, m.`message_id`, m.`last_error`
               FROM `nx_discord_announcements` a
               LEFT JOIN `nx_discord_messages` m ON m.`kind` = 'announcement' AND m.`ref` = CAST(a.`id` AS CHAR) AND m.`channel_id` = a.`channel_id`
              ORDER BY a.`created_at` DESC, a.`id` DESC LIMIT " . max(1, $perPage) . ' OFFSET ' . (max(1, $page) - 1) * max(1, $perPage),
        );

        return ['rows' => $rows, 'total' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_discord_announcements`')];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_discord_announcements` WHERE `id` = ?', [$id]);
    }

    /**
     * Stores the announcement and queues its message (posted, or edited in place).
     *
     * @param array{channel_id: string, title: string, body: string, color: ?int, role_id: ?string} $data
     */
    public function save(?int $id, array $data, int $actorId): int
    {
        DiscordClient::snowflake($data['channel_id']);
        $now = $this->clock->nowString();
        $row = [
            'channel_id' => $data['channel_id'],
            'title' => mb_substr($data['title'], 0, self::TITLE_MAX),
            'body' => mb_substr($data['body'], 0, self::TEXT_MAX),
            'color' => $data['color'],
            'role_id' => $data['role_id'],
            'updated_by' => $actorId,
            'updated_at' => $now,
        ];
        $id = $this->db->transaction(function () use ($id, $row, $actorId, $now): int {
            if ($id === null) {
                return $this->db->insert('nx_discord_announcements', $row + ['created_by' => $actorId, 'created_at' => $now]);
            }
            $this->db->update('nx_discord_announcements', $row, ['id' => $id]);

            return $id;
        });
        $this->channels->publish(AnnounceChannels::ANNOUNCEMENT, (string) $id, $row['channel_id'], $this->message($row));

        return $id;
    }

    /** Removes the message from Discord and deletes the announcement. */
    public function delete(int $id): void
    {
        $this->channels->remove(AnnounceChannels::ANNOUNCEMENT, (string) $id);
        $this->db->delete('nx_discord_announcements', ['id' => $id]);
    }

    /**
     * The Discord message (also used for the preview).
     *
     * @param array{title: string, body: string, color: ?int, role_id: ?string} $announcement
     * @return array<string, mixed>
     */
    public function message(array $announcement): array
    {
        $color = $announcement['color'];

        return $this->channels->mention($announcement['role_id']) + ['embeds' => [[
            'title' => mb_substr($announcement['title'], 0, self::TITLE_MAX),
            'description' => mb_substr($announcement['body'], 0, self::TEXT_MAX),
            'color' => $color !== null && $color >= 0 && $color <= 0xFFFFFF ? $color : $this->context->color(),
            'footer' => ['text' => mb_substr($this->context->brand(), 0, 2048)],
        ]]];
    }
}
