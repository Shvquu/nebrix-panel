<?php

declare(strict_types=1);

namespace Nebrix\Discord\Roles;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\BotState;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Integration\Discord\DiscordClient;
use Nebrix\Integration\IntegrationException;
use Psr\Log\LoggerInterface;

/**
 * Which roles the bot may hand out: the role exists, is not @everyone, is
 * not managed by an integration, is below the bot's highest role and has
 * none of the dangerous permissions (Administrator, Manage Server/Roles/
 * Channels/Messages/Webhooks, Ban, Kick, Mention Everyone, Moderate Members).
 *
 * The admin form checks with fresh data from Discord. Clicks and reactions
 * use the result cached in nx_discord_role_checks for a few minutes and
 * check again when it is older or a role change failed.
 */
final class RoleGuard
{
    /**
     * Kick, Ban, Administrator, Manage Channels, Manage Server, View Audit
     * Log, Manage Messages, Mention Everyone, Mute/Deafen/Move Members,
     * Manage Nicknames, Manage Roles, Manage Webhooks, Manage Expressions,
     * Manage Events, Manage Threads (would show every private ticket thread),
     * Moderate Members, Create Expressions/Events.
     */
    public const DANGEROUS = (1 << 1) | (1 << 2) | (1 << 3) | (1 << 4) | (1 << 5) | (1 << 7) | (1 << 13) | (1 << 17)
        | (1 << 22) | (1 << 23) | (1 << 24) | (1 << 27) | (1 << 28) | (1 << 29) | (1 << 30) | (1 << 33) | (1 << 34)
        | (1 << 40) | (1 << 43) | (1 << 44);

    /** Roles the panel uses for its own purposes; members may never pick them themselves. */
    private const RESERVED_SETTINGS = ['discord.tickets_staff_role', 'discord.role_linked', 'discord.role_active'];
    public const CACHE_SECONDS = 300;
    private const BOT_USER = 'bot.user_id';

    public function __construct(
        private readonly DiscordClient $client,
        private readonly BotContext $context,
        private readonly BotState $state,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Loads the roles of the server and the bot's roles from Discord, checks
     * every role and caches the results.
     *
     * @return list<array{id: string, name: string, position: int, safe: bool, reason: string|null}> highest role first
     *
     * @throws IntegrationException when Discord cannot be reached or refuses
     */
    public function refresh(): array
    {
        $token = $this->context->botToken();
        $guild = DiscordClient::snowflake($this->context->guildId());
        $roles = array_values(array_filter($this->client->botRequest($token, 'GET', '/guilds/' . $guild . '/roles'), 'is_array'));
        $botRoles = $this->client->memberRoles($token, $guild, $this->botUserId()) ?? [];

        $highest = 0;
        foreach ($roles as $role) {
            if (in_array((string) ($role['id'] ?? ''), $botRoles, true)) {
                $highest = max($highest, (int) ($role['position'] ?? 0));
            }
        }

        $result = [];
        $now = $this->clock->nowString();
        foreach ($roles as $role) {
            $id = (string) ($role['id'] ?? '');
            if (!Interaction::isSnowflake($id)) {
                continue;
            }
            $reason = match (true) {
                $id === $guild => 'everyone',
                in_array($id, $this->reservedRoles(), true) => 'reserved',
                (bool) ($role['managed'] ?? false) => 'managed',
                (self::permissions($role['permissions'] ?? '0') & self::DANGEROUS) !== 0 => 'dangerous',
                (int) ($role['position'] ?? 0) >= $highest => 'above_bot',
                default => null,
            };
            $name = mb_substr((string) ($role['name'] ?? ''), 0, 100);
            $result[] = ['id' => $id, 'name' => $name, 'position' => (int) ($role['position'] ?? 0), 'safe' => $reason === null, 'reason' => $reason];
            $this->store($id, $name, $reason, $now);
        }
        usort($result, static fn (array $a, array $b): int => $b['position'] <=> $a['position']);

        return $result;
    }

    /**
     * Fresh check of the given roles (admin form).
     *
     * @param list<string> $roleIds
     * @return array<string, string> role ID => reason (unknown, everyone, managed, above_bot, dangerous) for every role that may not be handed out
     *
     * @throws IntegrationException
     */
    public function problems(array $roleIds): array
    {
        $known = [];
        foreach ($this->refresh() as $role) {
            $known[$role['id']] = $role['reason'];
        }
        $problems = [];
        foreach ($roleIds as $roleId) {
            if (!array_key_exists($roleId, $known)) {
                $problems[$roleId] = 'unknown';
                $this->store($roleId, '', 'unknown', $this->clock->nowString());
            } elseif ($known[$roleId] !== null) {
                $problems[$roleId] = (string) $known[$roleId];
            }
        }

        return $problems;
    }

    /**
     * Whether the bot may hand out the role (cached, checked again after
     * CACHE_SECONDS). If Discord cannot be reached for the check, the
     * answer is no.
     */
    public function allowed(string $roleId): bool
    {
        if (!Interaction::isSnowflake($roleId)) {
            return false;
        }
        $row = $this->db->fetchOne('SELECT `safe`, `checked_at` FROM `nx_discord_role_checks` WHERE `role_id` = ?', [$roleId]);
        $fresh = $this->clock->now()->modify('-' . self::CACHE_SECONDS . ' seconds')->format('Y-m-d H:i:s');
        if ($row !== null && (string) $row['checked_at'] > $fresh) {
            return (int) $row['safe'] === 1;
        }
        try {
            $problems = $this->problems([$roleId]);
        } catch (IntegrationException $exception) {
            $this->logger->warning('Discord role check failed', ['role' => $roleId, 'error' => $exception->getMessage()]);

            return false;
        }

        return !isset($problems[$roleId]);
    }

    /** Forgets cached results, so the next use checks with Discord again. */
    public function forget(string ...$roleIds): void
    {
        foreach ($roleIds as $roleId) {
            $this->db->run('DELETE FROM `nx_discord_role_checks` WHERE `role_id` = ?', [$roleId]);
        }
    }

    /** Names of the roles from the last check (for answers and the admin page). */
    public function cachedName(string $roleId): ?string
    {
        $name = $this->db->fetchValue('SELECT `name` FROM `nx_discord_role_checks` WHERE `role_id` = ?', [$roleId]);

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * The bot's own user ID (GET /users/@me, remembered in nx_discord_state).
     *
     * @throws IntegrationException
     */
    public function botUserId(): string
    {
        $known = $this->knownBotUserId();
        if ($known !== null) {
            return $known;
        }
        $me = $this->client->botRequest($this->context->botToken(), 'GET', '/users/@me');
        $id = DiscordClient::snowflake((string) ($me['id'] ?? ''));
        $this->state->set(self::BOT_USER, $this->tokenTag() . ':' . $id);

        return $id;
    }

    /** The bot's user ID if it is already known for the current token (no API call). */
    public function knownBotUserId(): ?string
    {
        $known = (string) $this->state->get(self::BOT_USER);
        [$tag, $id] = array_pad(explode(':', $known, 2), 2, '');

        // Remembered for another bot token: unknown (the token was changed).
        return $tag === $this->tokenTag() && Interaction::isSnowflake($id) ? $id : null;
    }

    private function tokenTag(): string
    {
        return substr(hash('sha256', $this->context->botToken()), 0, 16);
    }

    /**
     * The support role of the ticket threads and the roles of the account
     * link: handing them out would grant access to tickets or fake a
     * customer status.
     *
     * @return list<string>
     */
    private function reservedRoles(): array
    {
        $roles = [];
        foreach (self::RESERVED_SETTINGS as $key) {
            $value = $this->context->settings()->string($key);
            if (Interaction::isSnowflake($value)) {
                $roles[] = $value;
            }
        }

        return $roles;
    }

    /** Admin text for a reason of problems(). */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            'everyone' => '@everyone cannot be handed out.',
            'reserved' => 'The role :role is used by the panel itself (support role of the tickets or a role of the account link) and cannot be picked by members.',
            'managed' => 'The role :role is managed by an integration or a bot.',
            'dangerous' => 'The role :role has dangerous permissions (e.g. Administrator, Manage Roles, Ban members).',
            'above_bot' => 'The role :role is not below the bot\'s highest role. Move the bot\'s role above it in the server settings.',
            default => 'The role :role does not exist on the server.',
        };
    }

    /**
     * Discord sends permissions as a decimal string. Values that do not fit
     * count as "all permissions" (and are therefore refused).
     */
    private static function permissions(mixed $value): int
    {
        $text = is_int($value) ? (string) $value : (is_string($value) ? $value : '');
        if ($text === '' || !ctype_digit($text)) {
            return PHP_INT_MAX;
        }

        return strlen($text) > 18 ? PHP_INT_MAX : (int) $text;
    }

    private function store(string $roleId, string $name, ?string $reason, string $now): void
    {
        $this->db->run(
            'INSERT INTO `nx_discord_role_checks` (`role_id`, `name`, `safe`, `reason`, `checked_at`) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `safe` = VALUES(`safe`), `reason` = VALUES(`reason`), `checked_at` = VALUES(`checked_at`)',
            [$roleId, $name, $reason === null ? 1 : 0, $reason, $now],
        );
    }
}
