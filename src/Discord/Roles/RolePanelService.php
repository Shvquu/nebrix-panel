<?php

declare(strict_types=1);

namespace Nebrix\Discord\Roles;

use Nebrix\Audit\AuditLogger;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Integration\Discord\DiscordClient;
use Nebrix\Integration\Discord\DiscordRateLimited;
use Nebrix\Integration\IntegrationException;
use Nebrix\Queue\JobQueue;
use Nebrix\Security\RateLimiter;
use Nebrix\Security\ValidationException;
use Nebrix\View\Translator;
use Psr\Log\LoggerInterface;

/**
 * Self-service role panels: a message (kind "role_panel") with one button
 * per role, a select menu or emoji reactions. Members pick roles
 * themselves; the bot only ever hands out roles that are configured on the
 * panel (checked against the database on every click) and that pass the
 * RoleGuard safety check.
 */
final class RolePanelService
{
    public const KIND = 'role_panel';
    public const JOB = 'discord.role_panel';
    public const MODES = ['buttons', 'select', 'reactions'];
    public const MAX_ROLES = 25;
    public const MAX_REACTIONS = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly DiscordMessenger $messenger,
        private readonly BotContext $context,
        private readonly RoleGuard $guard,
        private readonly JobQueue $jobs,
        private readonly AuditLogger $audit,
        private readonly DiscordClient $client,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
        private readonly Translator $translator,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_discord_role_panels` WHERE `id` = ?', [$id]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll(
            "SELECT p.*, (SELECT COUNT(*) FROM `nx_discord_role_panel_roles` r WHERE r.`panel_id` = p.`id`) AS `roles`,
                m.`status` AS `message_status`, m.`message_id`, m.`last_error`
             FROM `nx_discord_role_panels` p
             LEFT JOIN `nx_discord_messages` m ON m.`kind` = 'role_panel' AND m.`ref` = p.`id` AND m.`channel_id` = p.`channel_id`
             ORDER BY p.`id` DESC",
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function roles(int $panelId): array
    {
        return $this->db->fetchAll('SELECT * FROM `nx_discord_role_panel_roles` WHERE `panel_id` = ? ORDER BY `sort_order`, `id`', [$panelId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function message(int $panelId): ?array
    {
        $panel = $this->find($panelId);

        return $panel === null ? null : $this->messenger->row(self::KIND, (string) $panelId, (string) $panel['channel_id']);
    }

    /**
     * Creates or changes a panel. Every role is checked with fresh data
     * from Discord first. A panel whose message is posted is updated in
     * the channel right away.
     *
     * @param array<string, mixed> $input title, description, channel_id, mode, max_roles, unique_mode
     * @param list<array<string, mixed>> $roleRows role_id, label, emoji, description (rows without role are skipped)
     *
     * @throws ValidationException
     */
    public function save(?int $id, array $input, array $roleRows, ?int $actorId, ?string $ip = null): int
    {
        $old = $id !== null ? $this->find($id) : null;
        [$panel, $roles] = $this->normalize($input, $roleRows);
        try {
            $problems = $this->guard->problems(array_column($roles, 'role_id'));
        } catch (IntegrationException $exception) {
            $this->logger->warning('Discord roles could not be checked', ['error' => $exception->getMessage()]);

            throw ValidationException::withMessages(['roles' => 'Discord could not be reached to check the roles. Please try again later.']);
        }
        if ($problems !== []) {
            $errors = [];
            foreach ($problems as $roleId => $reason) {
                // Numeric array keys come back as integers.
                $errors[] = $this->translator->translate(RoleGuard::explain($reason), ['role' => $this->guard->cachedName((string) $roleId) ?? (string) $roleId]);
            }
            throw ValidationException::withMessages(['roles' => implode(' ', $errors)]);
        }

        $now = $this->clock->nowString();
        $id = $this->db->transaction(function () use ($id, $panel, $roles, $actorId, $now): int {
            if ($id === null) {
                $id = $this->db->insert('nx_discord_role_panels', $panel + ['created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now]);
            } else {
                $this->db->update('nx_discord_role_panels', $panel + ['updated_at' => $now], ['id' => $id]);
            }
            $keep = array_column($roles, 'role_id');
            foreach ($this->roles($id) as $existing) {
                if (!in_array((string) $existing['role_id'], $keep, true)) {
                    $this->db->delete('nx_discord_role_panel_roles', ['id' => (int) $existing['id']]);
                }
            }
            foreach ($roles as $order => $role) {
                $this->db->run(
                    'INSERT INTO `nx_discord_role_panel_roles` (`panel_id`, `role_id`, `label`, `emoji`, `description`, `sort_order`) VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `emoji` = VALUES(`emoji`), `description` = VALUES(`description`), `sort_order` = VALUES(`sort_order`)',
                    [$id, $role['role_id'], $role['label'], $role['emoji'], $role['description'], $order],
                );
            }

            return $id;
        });
        $this->audit->log($actorId, $old === null ? 'discord.role_panel_created' : 'discord.role_panel_updated', 'discord_role_panel', $id, ['title' => $panel['title'], 'mode' => $panel['mode'], 'roles' => array_column($roles, 'role_id')], $ip);

        if ($old !== null) {
            $posted = $this->messenger->row(self::KIND, (string) $id, (string) $old['channel_id']);
            if ($posted !== null && !in_array($posted['status'], ['deleting', 'deleted'], true)) {
                if ($old['channel_id'] !== $panel['channel_id']) {
                    $this->messenger->remove(self::KIND, (string) $id, (string) $old['channel_id']);
                }
                $this->publish($id, null);
            }
        }

        return $id;
    }

    /**
     * Posts the panel message or updates it in place; in reaction mode the
     * bot then adds the emojis to it.
     */
    public function publish(int $id, ?int $actorId, ?string $ip = null): void
    {
        $panel = $this->find($id) ?? throw new \InvalidArgumentException('Unknown role panel.');
        $roles = $this->roles($id);
        $rowId = $this->messenger->publish(self::KIND, (string) $id, (string) $panel['channel_id'], $this->panelMessage($panel, $roles));
        if ($panel['mode'] === 'reactions') {
            $revision = (int) $this->db->fetchValue('SELECT `revision` FROM `nx_discord_messages` WHERE `id` = ?', [$rowId]);
            $this->jobs->dispatch(self::JOB, ['op' => 'react', 'panel_id' => $id], self::JOB . ':react:' . $id . ':' . $revision . ':' . md5(implode(',', array_column($roles, 'emoji'))));
        }
        if ($actorId !== null) {
            $this->audit->log($actorId, 'discord.role_panel_posted', 'discord_role_panel', $id, ['channel' => $panel['channel_id']], $ip);
        }
    }

    /** Deletes the panel and its message in Discord. Roles members already have stay. */
    public function delete(int $id, ?int $actorId, ?string $ip = null): void
    {
        $panel = $this->find($id);
        if ($panel === null) {
            return;
        }
        $this->messenger->remove(self::KIND, (string) $id);
        $this->db->delete('nx_discord_role_panels', ['id' => $id]);
        $this->audit->log($actorId, 'discord.role_panel_deleted', 'discord_role_panel', $id, ['title' => $panel['title']], $ip);
    }

    /**
     * The panel message: title, description, the roles and the buttons or
     * select menu (reaction mode: the emojis are added by the bot).
     *
     * @param array<string, mixed> $panel
     * @param list<array<string, mixed>> $roles
     * @return array<string, mixed>
     */
    public function panelMessage(array $panel, array $roles): array
    {
        $id = (int) $panel['id'];
        $language = $this->context->channelLanguage();
        $lines = [];
        if (($panel['description'] ?? null) !== null && $panel['description'] !== '') {
            $lines[] = BotContext::escape((string) $panel['description']);
            $lines[] = '';
        }
        foreach ($roles as $role) {
            $line = ($role['emoji'] !== null && $role['emoji'] !== '' ? $role['emoji'] . ' ' : '') . '<@&' . $role['role_id'] . '>';
            if ($role['description'] !== null && $role['description'] !== '') {
                $line .= ' – ' . BotContext::escape((string) $role['description']);
            }
            $lines[] = $line;
        }
        $hint = match ((string) $panel['mode']) {
            'reactions' => 'React with an emoji to get the role; remove your reaction to give it back.',
            'select' => 'Choose your roles in the menu below.',
            default => 'Click a button to get the role; click again to give it back.',
        };
        $hint = $this->context->t($language, $hint);
        if ((int) $panel['unique_mode'] === 1) {
            $hint .= ' ' . $this->context->t($language, 'You can only have one of these roles at a time.');
        }
        $lines[] = '';
        $lines[] = '*' . $hint . '*';

        $components = [];
        if ($panel['mode'] === 'buttons') {
            foreach (array_chunk(array_slice($roles, 0, self::MAX_ROLES), 5) as $chunk) {
                $buttons = [];
                foreach ($chunk as $role) {
                    $button = ['type' => 2, 'style' => 2, 'label' => mb_substr((string) $role['label'], 0, 80), 'custom_id' => 'rolepanel:' . $id . ':' . $role['role_id']];
                    $emoji = self::emoji((string) ($role['emoji'] ?? ''));
                    if ($emoji !== null) {
                        $button['emoji'] = $emoji;
                    }
                    $buttons[] = $button;
                }
                $components[] = ['type' => 1, 'components' => $buttons];
            }
        } elseif ($panel['mode'] === 'select' && $roles !== []) {
            $options = [];
            foreach (array_slice($roles, 0, self::MAX_ROLES) as $role) {
                $option = ['label' => mb_substr((string) $role['label'], 0, 100), 'value' => (string) $role['role_id']];
                if ($role['description'] !== null && $role['description'] !== '') {
                    $option['description'] = mb_substr((string) $role['description'], 0, 100);
                }
                $emoji = self::emoji((string) ($role['emoji'] ?? ''));
                if ($emoji !== null) {
                    $option['emoji'] = $emoji;
                }
                $options[] = $option;
            }
            $components[] = ['type' => 1, 'components' => [[
                'type' => 3,
                'custom_id' => 'rolepanel:' . $id,
                'placeholder' => mb_substr($this->context->t($language, 'Choose your roles'), 0, 150),
                'min_values' => 0,
                'max_values' => $this->maxSelectable($panel, count($options)),
                'options' => $options,
            ]]];
        }

        return [
            'content' => '',
            'embeds' => [[
                'title' => mb_substr(BotContext::escape((string) $panel['title']), 0, 256),
                'description' => mb_substr(implode("\n", $lines), 0, 4096),
                'color' => $this->context->color(),
            ]],
            'components' => $components,
        ];
    }

    /**
     * A button click: gives the role or takes it back.
     */
    public function toggle(int $panelId, string $roleId, Interaction $interaction): string
    {
        $panel = $this->find($panelId);
        if ($panel === null || $panel['mode'] !== 'buttons') {
            return $this->context->t($interaction, 'This role panel no longer exists.');
        }
        $panelRoles = array_map('strval', array_column($this->roles($panelId), 'role_id'));
        if (!in_array($roleId, $panelRoles, true)) {
            return $this->context->t($interaction, 'This role is not offered on this panel.');
        }
        if (in_array($roleId, $interaction->memberRoles, true)) {
            return $this->change($panel, $interaction, [], [$roleId]);
        }
        $remove = (int) $panel['unique_mode'] === 1 ? array_values(array_diff(array_intersect($panelRoles, $interaction->memberRoles), [$roleId])) : [];

        return $this->change($panel, $interaction, [$roleId], $remove);
    }

    /**
     * A select menu: the member's roles of this panel become the selection
     * (other roles are never touched).
     *
     * @param list<string> $selected
     */
    public function select(int $panelId, array $selected, Interaction $interaction): string
    {
        $panel = $this->find($panelId);
        if ($panel === null || $panel['mode'] !== 'select') {
            return $this->context->t($interaction, 'This role panel no longer exists.');
        }
        $panelRoles = array_map('strval', array_column($this->roles($panelId), 'role_id'));
        $selected = array_values(array_unique($selected));
        if (array_diff($selected, $panelRoles) !== []) {
            return $this->context->t($interaction, 'This role is not offered on this panel.');
        }
        if (count($selected) > $this->maxSelectable($panel, count($panelRoles))) {
            return $this->context->t($interaction, 'You can choose at most :n roles here.', ['n' => $this->maxSelectable($panel, count($panelRoles))]);
        }
        $current = array_values(array_intersect($panelRoles, $interaction->memberRoles));

        return $this->change($panel, $interaction, array_values(array_diff($selected, $current)), array_values(array_diff($current, $selected)));
    }

    /**
     * A reaction on a panel message (gateway): queues the role change.
     *
     * @param array<string, mixed> $emoji the "emoji" of the event (id, name)
     * @param list<string> $memberRoles the member's roles (only sent with MESSAGE_REACTION_ADD)
     */
    public function react(int $panelId, string $userId, array $emoji, bool $added, array $memberRoles, string $channelId, string $messageId): void
    {
        $panel = $this->find($panelId);
        if ($panel === null || $panel['mode'] !== 'reactions') {
            return;
        }
        $roles = $this->roles($panelId);
        $roleId = null;
        foreach ($roles as $role) {
            if (self::sameEmoji((string) ($role['emoji'] ?? ''), $emoji)) {
                $roleId = (string) $role['role_id'];
                break;
            }
        }
        if ($roleId === null) {
            if ($added) {
                // Not an emoji of the panel: take it off again (needs "Manage Messages"; best effort).
                $encoded = self::encodeReaction($emoji);
                if ($encoded !== null) {
                    // At most one job per member, message and emoji per minute (reaction spam).
                    $this->jobs->dispatch(self::JOB, ['op' => 'unreact', 'channel' => $channelId, 'message' => $messageId, 'emoji' => $encoded, 'user' => $userId], self::JOB . ':unreact:' . $messageId . ':' . $userId . ':' . substr(hash('sha256', $encoded), 0, 12) . ':' . $this->clock->now()->format('YmdHi'));
                }
            }

            return;
        }
        if (!$this->withinLimit($userId)) {
            $this->logger->info('Role panel reaction ignored: rate limit', ['panel' => $panelId, 'user' => $userId]);

            return;
        }
        $panelRoles = array_map('strval', array_column($roles, 'role_id'));
        $add = $added ? [$roleId] : [];
        $remove = $added ? ((int) $panel['unique_mode'] === 1 ? array_values(array_diff(array_intersect($panelRoles, $memberRoles), [$roleId])) : []) : [$roleId];
        $this->jobs->dispatch(self::JOB, ['op' => 'change', 'panel_id' => $panelId, 'user' => $userId, 'add' => $add, 'remove' => $remove]);
    }

    /**
     * Applies a queued role change (job). Checks the panel and every role
     * again; rate limits bubble up as DiscordRateLimited for a retry.
     *
     * @param list<string> $add
     * @param list<string> $remove
     */
    public function applyQueued(int $panelId, string $userId, array $add, array $remove): void
    {
        if (!Interaction::isSnowflake($userId)) {
            return;
        }
        $panelRoles = array_map('strval', array_column($this->roles($panelId), 'role_id'));
        $add = array_values(array_filter(array_intersect($add, $panelRoles), $this->guard->allowed(...)));
        $remove = array_values(array_filter(array_intersect($remove, $panelRoles), $this->guard->allowed(...)));
        try {
            $this->apply($panelId, $userId, $add, $remove);
        } catch (DiscordRateLimited $limited) {
            throw $limited;
        } catch (IntegrationException $exception) {
            $this->logger->warning('Role panel change failed', ['panel' => $panelId, 'user' => $userId, 'error' => $exception->getMessage()]);
            $this->guard->forget(...$add, ...$remove);

            throw $exception;
        }
    }

    /**
     * Adds the panel's emojis to its message (job, after the message is
     * posted). Returns false while the message is not posted yet.
     */
    public function addReactions(int $panelId): bool
    {
        $panel = $this->find($panelId);
        if ($panel === null || $panel['mode'] !== 'reactions') {
            return true;
        }
        $row = $this->messenger->row(self::KIND, (string) $panelId, (string) $panel['channel_id']);
        if ($row === null || in_array($row['status'], ['failed', 'deleting', 'deleted'], true)) {
            return true;
        }
        if ($row['message_id'] === null || $row['status'] !== 'sent') {
            return false;
        }
        foreach ($this->roles($panelId) as $role) {
            $encoded = self::encodeStored((string) ($role['emoji'] ?? ''));
            if ($encoded !== null) {
                $this->client->botRequest($this->context->botToken(), 'PUT', '/channels/' . DiscordClient::snowflake((string) $panel['channel_id']) . '/messages/' . DiscordClient::snowflake((string) $row['message_id']) . '/reactions/' . $encoded . '/@me', null, [204]);
            }
        }

        return true;
    }

    /** Removes a foreign reaction from a panel message (job, best effort). */
    public function removeReaction(string $channelId, string $messageId, string $encodedEmoji, string $userId): void
    {
        if (preg_match('/^[A-Za-z0-9_%.-]{1,200}$/', $encodedEmoji) !== 1) {
            return;
        }
        try {
            $this->client->botRequest($this->context->botToken(), 'DELETE', '/channels/' . DiscordClient::snowflake($channelId) . '/messages/' . DiscordClient::snowflake($messageId) . '/reactions/' . $encodedEmoji . '/' . DiscordClient::snowflake($userId), null, [204]);
        } catch (DiscordRateLimited $limited) {
            throw $limited;
        } catch (IntegrationException $exception) {
            // Without "Manage Messages" the reaction simply stays.
            $this->logger->info('Foreign reaction on a role panel not removed', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * Discord's emoji object for buttons and select options, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function emoji(string $stored): ?array
    {
        if ($stored === '') {
            return null;
        }
        if (preg_match('/^<(a?):([A-Za-z0-9_]{2,32}):(\d{17,20})>$/', $stored, $m) === 1) {
            return ['id' => $m[3], 'name' => $m[2], 'animated' => $m[1] === 'a'];
        }

        return ['name' => $stored];
    }

    /** A unicode emoji or a custom server emoji <:name:id> / <a:name:id>. */
    public static function validEmoji(string $emoji): bool
    {
        return preg_match('/^<a?:[A-Za-z0-9_]{2,32}:\d{17,20}>$/', $emoji) === 1
            || preg_match('/^[0-9#*]\x{FE0F}?\x{20E3}$/u', $emoji) === 1
            || (preg_match('/^[^\x00-\x7F\s]{1,16}$/u', $emoji) === 1 && mb_strlen($emoji) <= 16);
    }

    /**
     * @param array<string, mixed> $panel
     */
    private function maxSelectable(array $panel, int $roles): int
    {
        if ((int) $panel['unique_mode'] === 1) {
            return 1;
        }
        $max = $panel['max_roles'] !== null ? (int) $panel['max_roles'] : $roles;

        return max(1, min($max, $roles, self::MAX_ROLES));
    }

    /**
     * Checks the limit and the roles, changes them and builds the answer.
     *
     * @param array<string, mixed> $panel
     * @param list<string> $add
     * @param list<string> $remove
     */
    private function change(array $panel, Interaction $interaction, array $add, array $remove): string
    {
        if ($add === [] && $remove === []) {
            return $this->context->t($interaction, 'Nothing changed.');
        }
        foreach ($add as $roleId) {
            if (!$this->guard->allowed($roleId)) {
                return $this->context->t($interaction, 'The bot cannot hand out this role at the moment. Please contact the team.');
            }
        }
        // Unsafe roles are never touched, not even to take them away.
        $remove = array_values(array_filter($remove, $this->guard->allowed(...)));
        if ($add === [] && $remove === []) {
            return $this->context->t($interaction, 'The bot cannot hand out this role at the moment. Please contact the team.');
        }
        if (!$this->withinLimit($interaction->userId)) {
            return $this->context->t($interaction, 'Too many role changes. Please wait a minute.');
        }
        try {
            $this->apply((int) $panel['id'], $interaction->userId, $add, $remove);
        } catch (DiscordRateLimited $limited) {
            $this->jobs->dispatch(self::JOB, ['op' => 'change', 'panel_id' => (int) $panel['id'], 'user' => $interaction->userId, 'add' => $add, 'remove' => $remove], null, 5, $this->clock->now()->modify('+' . max(1, (int) ceil($limited->retryAfter)) . ' seconds'));

            return $this->context->t($interaction, 'Discord is busy right now – your roles will be updated in a moment.');
        } catch (IntegrationException $exception) {
            $this->logger->warning('Role panel change failed', ['panel' => $panel['id'], 'user' => $interaction->userId, 'error' => $exception->getMessage()]);
            // Check the roles again before the next attempt (e.g. the bot's role was moved).
            $this->guard->forget(...$add, ...$remove);

            return $this->context->t($interaction, 'Your roles could not be changed. Please try again later or contact the team.');
        }

        $parts = [];
        if ($add !== []) {
            $parts[] = $this->context->t($interaction, 'Added: :roles', ['roles' => self::mentions($add)]);
        }
        if ($remove !== []) {
            $parts[] = $this->context->t($interaction, 'Removed: :roles', ['roles' => self::mentions($remove)]);
        }

        return implode("\n", $parts);
    }

    /**
     * @param list<string> $add
     * @param list<string> $remove
     *
     * @throws IntegrationException
     */
    private function apply(int $panelId, string $userId, array $add, array $remove): void
    {
        $token = $this->context->botToken();
        $guild = $this->context->guildId();
        $reason = 'Role panel #' . $panelId . ' (self-service)';
        foreach ($remove as $roleId) {
            $this->client->removeRole($token, $guild, $userId, $roleId, $reason);
        }
        foreach ($add as $roleId) {
            $this->client->addRole($token, $guild, $userId, $roleId, $reason);
        }
    }

    private function withinLimit(string $userId): bool
    {
        return $this->limiter->attempt('discord.roles:' . $userId, max(1, $this->context->settings()->int('discord.role_changes_per_minute') ?: 10), 60);
    }

    /**
     * @param list<string> $roles
     */
    private static function mentions(array $roles): string
    {
        return implode(', ', array_map(static fn (string $role): string => '<@&' . $role . '>', $roles));
    }

    /**
     * @param array<string, mixed> $event emoji of a gateway event
     */
    private static function sameEmoji(string $stored, array $event): bool
    {
        if ($stored === '') {
            return false;
        }
        $eventId = isset($event['id']) && is_scalar($event['id']) ? (string) $event['id'] : '';
        if (preg_match('/^<a?:[A-Za-z0-9_]{2,32}:(\d{17,20})>$/', $stored, $m) === 1) {
            return $eventId === $m[1];
        }

        return $eventId === '' && self::plain($stored) === self::plain((string) ($event['name'] ?? ''));
    }

    /** Unicode emojis without the variation selector (sent either way). */
    private static function plain(string $emoji): string
    {
        return str_replace("\u{FE0F}", '', $emoji);
    }

    /** URL form of a stored emoji for the reactions endpoint. */
    private static function encodeStored(string $stored): ?string
    {
        if ($stored === '') {
            return null;
        }
        if (preg_match('/^<a?:([A-Za-z0-9_]{2,32}):(\d{17,20})>$/', $stored, $m) === 1) {
            return rawurlencode($m[1] . ':' . $m[2]);
        }

        return rawurlencode($stored);
    }

    /**
     * URL form of the emoji of a gateway event.
     *
     * @param array<string, mixed> $emoji
     */
    private static function encodeReaction(array $emoji): ?string
    {
        $name = is_string($emoji['name'] ?? null) ? $emoji['name'] : '';
        $id = isset($emoji['id']) && is_scalar($emoji['id']) ? (string) $emoji['id'] : '';
        if ($id !== '') {
            return Interaction::isSnowflake($id) && preg_match('/^[A-Za-z0-9_]{1,32}$/', $name) === 1 ? rawurlencode($name . ':' . $id) : null;
        }

        return $name !== '' && mb_strlen($name) <= 16 ? rawurlencode($name) : null;
    }

    /**
     * Checks the panel input.
     *
     * @param array<string, mixed> $input
     * @param list<array<string, mixed>> $roleRows
     * @return array{0: array{title: string, description: string|null, channel_id: string, mode: string, max_roles: int|null, unique_mode: int}, 1: list<array{role_id: string, label: string, emoji: string|null, description: string|null}>}
     *
     * @throws ValidationException
     */
    private function normalize(array $input, array $roleRows): array
    {
        $errors = [];
        $title = trim((string) ($input['title'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $channel = trim((string) ($input['channel_id'] ?? ''));
        $mode = (string) ($input['mode'] ?? 'buttons');
        $unique = in_array($input['unique_mode'] ?? false, [true, 1, '1', 'on'], true) ? 1 : 0;
        $maxRaw = trim((string) ($input['max_roles'] ?? ''));
        $max = $maxRaw === '' ? null : filter_var($maxRaw, FILTER_VALIDATE_INT);

        if ($title === '' || mb_strlen($title) > 100) {
            $errors['title'] = 'Enter a title (at most 100 characters).';
        }
        if (mb_strlen($description) > 2000) {
            $errors['description'] = 'The description may have at most 2000 characters.';
        }
        if (!Interaction::isSnowflake($channel)) {
            $errors['channel_id'] = 'Enter a valid channel ID.';
        }
        if (!in_array($mode, self::MODES, true)) {
            $errors['mode'] = 'Choose buttons, a select menu or reactions.';
        }
        if ($max === false || ($max !== null && ($max < 1 || $max > self::MAX_ROLES))) {
            $errors['max_roles'] = 'Between 1 and 25 roles, or empty for no limit.';
        }

        $roles = [];
        $rowErrors = [];
        foreach ($roleRows as $row) {
            $roleId = trim((string) ($row['role_id'] ?? ''));
            if ($roleId === '') {
                continue;
            }
            $label = trim((string) ($row['label'] ?? ''));
            $emoji = trim((string) ($row['emoji'] ?? ''));
            $roleDescription = trim((string) ($row['description'] ?? ''));
            if (!Interaction::isSnowflake($roleId)) {
                $rowErrors[] = 'Every role needs a valid role ID.';
            } elseif (isset($roles[$roleId])) {
                $rowErrors[] = 'Each role can only be on a panel once.';
            }
            if ($label === '' || mb_strlen($label) > 80) {
                $rowErrors[] = 'Every role needs a label (at most 80 characters).';
            }
            if ($emoji !== '' && !self::validEmoji($emoji)) {
                $rowErrors[] = 'Use a single emoji or a server emoji like <:name:123456789012345678>.';
            }
            if (mb_strlen($roleDescription) > 100) {
                $rowErrors[] = 'Role descriptions may have at most 100 characters.';
            }
            if ($mode === 'reactions' && $emoji === '') {
                $rowErrors[] = 'In reaction mode every role needs an emoji.';
            }
            $roles[$roleId] = ['role_id' => $roleId, 'label' => mb_substr($label, 0, 80), 'emoji' => $emoji !== '' ? $emoji : null, 'description' => $roleDescription !== '' ? mb_substr($roleDescription, 0, 100) : null];
        }
        if ($mode === 'reactions') {
            $emojis = array_map(static fn (array $r): string => self::plain((string) $r['emoji']), $roles);
            if (count($emojis) !== count(array_unique($emojis))) {
                $rowErrors[] = 'In reaction mode every role needs a different emoji.';
            }
        }
        if ($roles === []) {
            $rowErrors[] = 'Add at least one role.';
        } elseif (count($roles) > ($mode === 'reactions' ? self::MAX_REACTIONS : self::MAX_ROLES)) {
            $rowErrors[] = $mode === 'reactions' ? 'At most 20 roles in reaction mode.' : 'At most 25 roles per panel.';
        }
        if ($rowErrors !== []) {
            $errors['roles'] = implode(' ', array_map(fn (string $error): string => $this->translator->translate($error), array_values(array_unique($rowErrors))));
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            ['title' => $title, 'description' => $description !== '' ? $description : null, 'channel_id' => $channel, 'mode' => $mode, 'max_roles' => $mode === 'select' && $max !== null ? (int) $max : null, 'unique_mode' => $unique],
            array_values($roles),
        ];
    }
}
