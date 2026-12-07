<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Small key/value state of the bot (nx_discord_state): gateway connection,
 * last heartbeat, last error, command registration. Values are short texts
 * without secrets.
 */
final class BotState
{
    public function __construct(private readonly Connection $db, private readonly Clock $clock)
    {
    }

    public function set(string $name, ?string $value): void
    {
        $this->db->run(
            'INSERT INTO `nx_discord_state` (`name`, `value`, `updated_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = VALUES(`updated_at`)',
            [mb_substr($name, 0, 60), $value === null ? null : mb_substr($value, 0, 500), $this->clock->nowString()],
        );
    }

    public function get(string $name): ?string
    {
        $value = $this->db->fetchValue('SELECT `value` FROM `nx_discord_state` WHERE `name` = ?', [$name]);

        return $value === null ? null : (string) $value;
    }

    /**
     * @return array<string, array{value: string|null, updated_at: string}>
     */
    public function all(): array
    {
        $state = [];
        foreach ($this->db->fetchAll('SELECT `name`, `value`, `updated_at` FROM `nx_discord_state` ORDER BY `name`') as $row) {
            $state[(string) $row['name']] = ['value' => $row['value'] === null ? null : (string) $row['value'], 'updated_at' => (string) $row['updated_at']];
        }

        return $state;
    }

    /** Forgets answered interaction IDs after a day (signed requests expire after five minutes). */
    public function pruneInteractions(): int
    {
        return $this->db->run('DELETE FROM `nx_discord_interactions` WHERE `received_at` < ?', [$this->clock->now()->modify('-1 day')->format('Y-m-d H:i:s')])->rowCount();
    }
}
