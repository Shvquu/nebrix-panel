<?php

declare(strict_types=1);

namespace Nebrix\Discord\Giveaways;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Audit\AuditLogger;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Security\ValidationException;

/**
 * Giveaways on the Discord server, the same code for Admin → Discord →
 * Giveaways and the /giveaway command.
 *
 * Life cycle: scheduled (start in the future) → running (message with
 * "Enter" / "Leave" buttons in the channel) → ended (winners drawn) or
 * cancelled. The draw is a conditional status change (running → ended), so
 * a giveaway is drawn exactly once even when the scheduler runs twice at the
 * same time. Winners are drawn with random_int() from the valid entries;
 * "linked" and "active service" requirements are checked again at the draw.
 *
 * The channel message (kind "giveaway") is refreshed at most every 30
 * seconds while members click; the scheduler task catches up.
 */
final class GiveawayService
{
    public const KIND = 'giveaway';
    public const KIND_WINNERS = 'giveaway_winners';
    public const REQUIREMENTS = ['none', 'linked', 'active_service', 'role'];
    public const MAX_WINNERS = 20;
    public const MAX_DURATION = 30 * 86400;
    public const REFRESH_SECONDS = 30;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly DiscordMessenger $messenger,
        private readonly BotContext $context,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_discord_giveaways` WHERE `id` = ?', [$id]);
    }

    /**
     * Giveaways with their number of entries and winners, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function all(int $limit = 200): array
    {
        return $this->db->fetchAll(
            'SELECT g.*,
                (SELECT COUNT(*) FROM `nx_discord_giveaway_entries` e WHERE e.`giveaway_id` = g.`id`) AS `entries`,
                (SELECT COUNT(*) FROM `nx_discord_giveaway_winners` w WHERE w.`giveaway_id` = g.`id` AND w.`rerolled` = 0) AS `winners`
             FROM `nx_discord_giveaways` g ORDER BY g.`id` DESC LIMIT ' . max(1, min(1000, $limit)),
        );
    }

    public function entriesCount(int $id): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_discord_giveaway_entries` WHERE `giveaway_id` = ?', [$id]);
    }

    /**
     * Winners with the panel account linked now (if any).
     *
     * @return list<array<string, mixed>>
     */
    public function winners(int $id, bool $withRerolled = true): array
    {
        return $this->db->fetchAll(
            'SELECT w.*, u.`id` AS `customer_id`, u.`email` AS `customer_email`, u.`first_name`, u.`last_name`
             FROM `nx_discord_giveaway_winners` w
             LEFT JOIN `nx_discord_links` l ON l.`discord_id` = w.`discord_user_id`
             LEFT JOIN `nx_users` u ON u.`id` = COALESCE(w.`user_id`, l.`user_id`)
             WHERE w.`giveaway_id` = ?' . ($withRerolled ? '' : ' AND w.`rerolled` = 0') . '
             ORDER BY w.`round`, w.`id`',
            [$id],
        );
    }

    /**
     * Checks and normalizes giveaway data (admin form and slash command).
     *
     * @param array<string, mixed> $input title, prize, description, channel_id, winners_count, starts_at, ends_at (UTC "Y-m-d H:i:s"), requirement, requirement_role_id
     * @return array{title: string, prize: string, description: string|null, channel_id: string, winners_count: int, starts_at: string|null, ends_at: string, requirement: string, requirement_role_id: string|null}
     *
     * @throws ValidationException
     */
    public function normalize(array $input, bool $running = false): array
    {
        $errors = [];
        $prize = trim((string) ($input['prize'] ?? ''));
        $title = trim((string) ($input['title'] ?? '')) ?: mb_substr($prize, 0, 100);
        $description = trim((string) ($input['description'] ?? ''));
        $channel = trim((string) ($input['channel_id'] ?? ''));
        $winners = filter_var($input['winners_count'] ?? 1, FILTER_VALIDATE_INT);
        $requirement = (string) ($input['requirement'] ?? 'none');
        $role = trim((string) ($input['requirement_role_id'] ?? ''));
        $now = $this->clock->now();

        if ($prize === '' || mb_strlen($prize) > 200) {
            $errors['prize'] = 'Enter the prize (at most 200 characters).';
        }
        if (mb_strlen($title) > 100) {
            $errors['title'] = 'The title may have at most 100 characters.';
        }
        if (mb_strlen($description) > 1500) {
            $errors['description'] = 'The description may have at most 1500 characters.';
        }
        if (!Interaction::isSnowflake($channel)) {
            $errors['channel_id'] = 'Enter a valid channel ID.';
        }
        if ($winners === false || $winners < 1 || $winners > self::MAX_WINNERS) {
            $errors['winners_count'] = 'Between 1 and 20 winners.';
        }
        if (!in_array($requirement, self::REQUIREMENTS, true)) {
            $errors['requirement'] = 'Choose a valid requirement.';
        } elseif ($requirement === 'role' && !Interaction::isSnowflake($role)) {
            $errors['requirement_role_id'] = 'Enter the ID of the required role.';
        }

        $start = self::parseUtc($input['starts_at'] ?? null);
        $end = self::parseUtc($input['ends_at'] ?? null);
        if (($input['starts_at'] ?? null) !== null && ($input['starts_at'] ?? '') !== '' && $start === null) {
            $errors['starts_at'] = 'Enter a valid date and time.';
        }
        $from = !$running && $start !== null && $start > $now ? $start : $now;
        if ($end === null) {
            $errors['ends_at'] = 'Enter a valid date and time.';
        } elseif ($end <= $now || $end <= $from) {
            $errors['ends_at'] = 'The end must be in the future and after the start.';
        } elseif ($end->getTimestamp() - $from->getTimestamp() > self::MAX_DURATION) {
            $errors['ends_at'] = 'A giveaway runs for at most 30 days.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        assert($end !== null && is_int($winners));

        return [
            'title' => $title,
            'prize' => $prize,
            'description' => $description !== '' ? $description : null,
            'channel_id' => $channel,
            'winners_count' => $winners,
            'starts_at' => $start !== null && $start > $now ? $start->format('Y-m-d H:i:s') : null,
            'ends_at' => $end->format('Y-m-d H:i:s'),
            'requirement' => $requirement,
            'requirement_role_id' => $requirement === 'role' ? $role : null,
        ];
    }

    /**
     * @param array<string, mixed> $input see normalize()
     *
     * @throws ValidationException
     */
    public function create(array $input, ?int $actorId, ?string $ip = null, string $via = 'admin'): int
    {
        $data = $this->normalize($input);
        $now = $this->clock->nowString();
        $id = $this->db->insert('nx_discord_giveaways', $data + [
            'status' => $data['starts_at'] !== null ? 'scheduled' : 'running',
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->log($actorId, 'discord.giveaway_created', 'discord_giveaway', $id, ['prize' => $data['prize'], 'channel' => $data['channel_id'], 'ends_at' => $data['ends_at'], 'via' => $via], $ip);
        if ($data['starts_at'] === null) {
            $this->sync($id, true);
        }

        return $id;
    }

    /**
     * Changes a giveaway that has not ended. A new channel moves the message.
     *
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public function update(int $id, array $input, ?int $actorId, ?string $ip = null): void
    {
        $giveaway = $this->find($id);
        if ($giveaway === null || !in_array($giveaway['status'], ['scheduled', 'running'], true)) {
            throw ValidationException::withMessages(['prize' => 'Only giveaways that have not ended can be changed.']);
        }
        $running = $giveaway['status'] === 'running';
        $data = $this->normalize($input, $running);
        if ($running) {
            unset($data['starts_at']);
        }
        $this->db->update('nx_discord_giveaways', $data + ['updated_at' => $this->clock->nowString()], ['id' => $id]);
        if ($data['channel_id'] !== $giveaway['channel_id']) {
            $this->messenger->remove(self::KIND, (string) $id, (string) $giveaway['channel_id']);
        }
        if (!$running && $data['starts_at'] === null) {
            $this->start($id);
        }
        $this->audit->log($actorId, 'discord.giveaway_updated', 'discord_giveaway', $id, ['prize' => $data['prize'], 'ends_at' => $data['ends_at']], $ip);
        if ($running) {
            $this->sync($id, true);
        }
    }

    /** Cancels a scheduled or running giveaway; nobody wins. */
    public function cancel(int $id, ?int $actorId, ?string $ip = null, string $via = 'admin'): bool
    {
        $now = $this->clock->nowString();
        $changed = $this->db->run(
            "UPDATE `nx_discord_giveaways` SET `status` = 'cancelled', `ended_at` = ?, `updated_at` = ? WHERE `id` = ? AND `status` IN ('scheduled', 'running')",
            [$now, $now, $id],
        )->rowCount() === 1;
        if ($changed) {
            $this->audit->log($actorId, 'discord.giveaway_cancelled', 'discord_giveaway', $id, ['via' => $via], $ip);
            $giveaway = $this->find($id);
            if ($giveaway !== null && $this->messenger->row(self::KIND, (string) $id, (string) $giveaway['channel_id']) !== null) {
                $this->sync($id, true);
            }
        }

        return $changed;
    }

    /**
     * Ends a running giveaway now and draws the winners.
     *
     * @return list<string>|null the winners, null when the giveaway was not running
     */
    public function endNow(int $id, ?int $actorId, ?string $ip = null, string $via = 'admin'): ?array
    {
        $now = $this->clock->nowString();
        $this->db->run("UPDATE `nx_discord_giveaways` SET `ends_at` = ?, `updated_at` = ? WHERE `id` = ? AND `status` = 'running' AND `ends_at` > ?", [$now, $now, $id, $now]);
        $winners = $this->draw($id);
        if ($winners !== null) {
            $this->audit->log($actorId, 'discord.giveaway_ended', 'discord_giveaway', $id, ['winners' => $winners, 'via' => $via], $ip);
        }

        return $winners;
    }

    /**
     * Ends a running giveaway and draws its winners – exactly once: only
     * the caller whose status change succeeds draws.
     *
     * @return list<string>|null the drawn winners, null if another run drew (or it is not running)
     */
    public function draw(int $id): ?array
    {
        $now = $this->clock->nowString();
        // Ending and drawing in one transaction: a crash in between leaves the
        // giveaway running, so the next scheduler run draws it again.
        $drawn = $this->db->transaction(function () use ($id, $now): ?array {
            $won = $this->db->run(
                "UPDATE `nx_discord_giveaways` SET `status` = 'ended', `ended_at` = ?, `updated_at` = ? WHERE `id` = ? AND `status` = 'running'",
                [$now, $now, $id],
            )->rowCount() === 1;
            $giveaway = $won ? $this->find($id) : null;
            if ($giveaway === null) {
                return null;
            }
            $candidates = $this->candidates($giveaway);
            $picked = self::pick(array_keys($candidates), (int) $giveaway['winners_count']);
            foreach ($picked as $discordId) {
                $this->db->insert('nx_discord_giveaway_winners', [
                    'giveaway_id' => $id, 'discord_user_id' => $discordId, 'user_id' => $candidates[$discordId],
                    'round' => 1, 'rerolled' => 0, 'drawn_at' => $now,
                ]);
            }

            return [$giveaway, $picked];
        });
        if ($drawn === null) {
            return null;
        }
        [$giveaway, $picked] = $drawn;
        $this->sync($id, true);
        if ($picked !== []) {
            $this->announce($giveaway, $picked, 1, false);
        }

        return $picked;
    }

    /**
     * Draws a new winner from the entries that have not won yet. With
     * $replace, that winner is replaced (marked as rerolled); without it,
     * one more winner is drawn.
     *
     * @return string|null the new winner, null when no entry is left
     *
     * @throws ValidationException when the giveaway has not ended or $replace is no current winner
     */
    public function reroll(int $id, ?string $replace, ?int $actorId, ?string $ip = null, string $via = 'admin'): ?string
    {
        $result = $this->db->transaction(function () use ($id, $replace): ?array {
            $giveaway = $this->db->fetchOne('SELECT * FROM `nx_discord_giveaways` WHERE `id` = ? FOR UPDATE', [$id]);
            if ($giveaway === null || $giveaway['status'] !== 'ended') {
                throw ValidationException::withMessages(['winner' => 'Only ended giveaways can be rerolled.']);
            }
            if ($replace !== null && $this->db->fetchValue('SELECT `id` FROM `nx_discord_giveaway_winners` WHERE `giveaway_id` = ? AND `discord_user_id` = ? AND `rerolled` = 0', [$id, $replace]) === null) {
                throw ValidationException::withMessages(['winner' => 'This member is not a current winner of the giveaway.']);
            }
            $candidates = $this->candidates($giveaway);
            $picked = self::pick(array_keys($candidates), 1);
            if ($picked === []) {
                return null;
            }
            $round = (int) $this->db->fetchValue('SELECT COALESCE(MAX(`round`), 1) FROM `nx_discord_giveaway_winners` WHERE `giveaway_id` = ?', [$id]) + 1;
            if ($replace !== null) {
                $this->db->update('nx_discord_giveaway_winners', ['rerolled' => 1], ['giveaway_id' => $id, 'discord_user_id' => $replace]);
            }
            $this->db->insert('nx_discord_giveaway_winners', [
                'giveaway_id' => $id, 'discord_user_id' => $picked[0], 'user_id' => $candidates[$picked[0]],
                'round' => $round, 'rerolled' => 0, 'drawn_at' => $this->clock->nowString(),
            ]);

            return ['giveaway' => $giveaway, 'winner' => $picked[0], 'round' => $round];
        });
        if ($result === null) {
            return null;
        }
        $this->audit->log($actorId, 'discord.giveaway_rerolled', 'discord_giveaway', $id, ['replaced' => $replace, 'winner' => $result['winner'], 'via' => $via], $ip);
        $this->sync($id, true);
        $this->announce($result['giveaway'], [$result['winner']], (int) $result['round'], true);

        return (string) $result['winner'];
    }

    /**
     * Enters the member who clicked "Enter".
     *
     * @return string joined, already, ended, linked, active_service, role (requirement not met)
     */
    public function enter(int $id, Interaction $interaction): string
    {
        $giveaway = $this->find($id);
        if ($giveaway === null || !$this->isOpen($giveaway)) {
            return 'ended';
        }
        $missing = $this->missingRequirement($giveaway, $interaction->userId, $interaction->memberRoles);
        if ($missing !== null) {
            return $missing;
        }
        $user = $this->context->linkedUser($interaction->userId);
        $inserted = $this->db->run(
            'INSERT IGNORE INTO `nx_discord_giveaway_entries` (`giveaway_id`, `discord_user_id`, `user_id`, `created_at`) VALUES (?, ?, ?, ?)',
            [$id, $interaction->userId, $user?->id, $this->clock->nowString()],
        )->rowCount() === 1;
        if (!$inserted) {
            return 'already';
        }
        $this->sync($id);

        return 'joined';
    }

    /**
     * @return string left, not_entered, ended
     */
    public function leave(int $id, string $discordUserId): string
    {
        $giveaway = $this->find($id);
        if ($giveaway === null || !$this->isOpen($giveaway)) {
            return 'ended';
        }
        $deleted = $this->db->run('DELETE FROM `nx_discord_giveaway_entries` WHERE `giveaway_id` = ? AND `discord_user_id` = ?', [$id, $discordUserId])->rowCount() === 1;
        if (!$deleted) {
            return 'not_entered';
        }
        $this->sync($id);

        return 'left';
    }

    /**
     * Scheduler (every minute): starts due giveaways, draws ended ones and
     * refreshes entry counters.
     *
     * @return array{started: int, drawn: int, refreshed: int}
     */
    public function tick(): array
    {
        $now = $this->clock->nowString();
        $started = 0;
        foreach ($this->db->fetchAll("SELECT `id` FROM `nx_discord_giveaways` WHERE `status` = 'scheduled' AND `starts_at` <= ? ORDER BY `id` LIMIT 100", [$now]) as $row) {
            $started += $this->start((int) $row['id']) ? 1 : 0;
        }
        $drawn = 0;
        foreach ($this->db->fetchAll("SELECT `id` FROM `nx_discord_giveaways` WHERE `status` = 'running' AND `ends_at` <= ? ORDER BY `ends_at` LIMIT 100", [$now]) as $row) {
            $drawn += $this->draw((int) $row['id']) !== null ? 1 : 0;
        }
        $refreshed = 0;
        foreach ($this->db->fetchAll("SELECT `id` FROM `nx_discord_giveaways` WHERE `status` = 'running' ORDER BY `id` LIMIT 200") as $row) {
            $refreshed += $this->sync((int) $row['id']) ? 1 : 0;
        }

        return ['started' => $started, 'drawn' => $drawn, 'refreshed' => $refreshed];
    }

    /**
     * Stores the current channel message of the giveaway (the messenger
     * only queues a delivery when it changed). Without $force at most once
     * every REFRESH_SECONDS, so clicks do not edit the message every time.
     */
    public function sync(int $id, bool $force = false): bool
    {
        $now = $this->clock->now();
        if ($force) {
            $this->db->update('nx_discord_giveaways', ['message_synced_at' => $now->format('Y-m-d H:i:s')], ['id' => $id]);
        } elseif ($this->db->run(
            'UPDATE `nx_discord_giveaways` SET `message_synced_at` = ? WHERE `id` = ? AND (`message_synced_at` IS NULL OR `message_synced_at` <= ?)',
            [$now->format('Y-m-d H:i:s'), $id, $now->modify('-' . self::REFRESH_SECONDS . ' seconds')->format('Y-m-d H:i:s')],
        )->rowCount() !== 1) {
            return false;
        }
        $giveaway = $this->find($id);
        if ($giveaway === null || $giveaway['status'] === 'scheduled' || !$this->messenger->available()) {
            return false;
        }
        $this->messenger->publish(self::KIND, (string) $id, (string) $giveaway['channel_id'], $this->message($giveaway));

        return true;
    }

    /**
     * The channel message: prize, description, end, entries, requirement
     * and the buttons while it runs; the winners once it ended.
     *
     * @param array<string, mixed> $giveaway
     * @return array<string, mixed>
     */
    public function message(array $giveaway): array
    {
        $id = (int) $giveaway['id'];
        $language = $this->context->channelLanguage();
        $t = fn (string $text, array $replace = []): string => $this->context->t($language, $text, $replace);
        $end = self::timestamp((string) $giveaway['ends_at']);
        $status = (string) $giveaway['status'];

        $lines = ['**' . $t('Prize') . ':** ' . BotContext::escape((string) $giveaway['prize'])];
        if (($giveaway['description'] ?? null) !== null && $giveaway['description'] !== '') {
            $lines[] = '';
            $lines[] = BotContext::escape((string) $giveaway['description']);
        }
        $lines[] = '';
        if ($status === 'running') {
            $lines[] = $t('Ends :relative (:date)', ['relative' => '<t:' . $end . ':R>', 'date' => '<t:' . $end . ':f>']);
            $lines[] = $t('Click "Enter" to take part.');
        } elseif ($status === 'ended') {
            $winners = array_column($this->winners($id, false), 'discord_user_id');
            $lines[] = $t('Ended :date', ['date' => '<t:' . self::timestamp((string) ($giveaway['ended_at'] ?? $giveaway['ends_at'])) . ':f>']);
            $lines[] = $winners !== []
                ? '**' . $t('Winners') . ':** ' . implode(', ', array_map(static fn (string $user): string => '<@' . $user . '>', $winners))
                : $t('No valid entries – there is no winner.');
        } else {
            $lines[] = $t('This giveaway was cancelled.');
        }

        $embed = [
            'title' => mb_substr('🎉 ' . BotContext::escape((string) $giveaway['title']), 0, 256),
            'description' => mb_substr(implode("\n", $lines), 0, 4096),
            'color' => $status === 'running' ? $this->context->color() : 0x99AAB5,
            'fields' => [
                ['name' => $t('Entries'), 'value' => (string) $this->entriesCount($id), 'inline' => true],
                ['name' => $t('Winners'), 'value' => (string) (int) $giveaway['winners_count'], 'inline' => true],
                ['name' => $t('Requirement'), 'value' => $this->requirementText($giveaway, $language), 'inline' => true],
            ],
            'footer' => ['text' => $t('Giveaway #:id', ['id' => $id]) . ' · ' . $this->context->brand()],
            'timestamp' => (new DateTimeImmutable('@' . $end))->format('Y-m-d\TH:i:s\Z'),
        ];
        $components = $status !== 'running' ? [] : [[
            'type' => 1,
            'components' => [
                ['type' => 2, 'style' => 3, 'label' => $t('Enter'), 'emoji' => ['name' => '🎉'], 'custom_id' => 'giveaway:enter:' . $id],
                ['type' => 2, 'style' => 2, 'label' => $t('Leave the giveaway'), 'custom_id' => 'giveaway:leave:' . $id],
            ],
        ]];

        return ['content' => '', 'embeds' => [$embed], 'components' => $components];
    }

    /**
     * The requirement in the language of $language (for embeds and answers).
     *
     * @param array<string, mixed> $giveaway
     */
    public function requirementText(array $giveaway, string $language): string
    {
        return match ((string) $giveaway['requirement']) {
            'linked' => $this->context->t($language, 'Linked customer account'),
            'active_service' => $this->context->t($language, 'Customer with an active service'),
            'role' => $this->context->t($language, 'Role :role', ['role' => '<@&' . $giveaway['requirement_role_id'] . '>']),
            default => $this->context->t($language, 'None'),
        };
    }

    /**
     * Parses durations like "1d 2h", "30m", "1w" into seconds.
     */
    public static function parseDuration(string $text): ?int
    {
        $text = strtolower(trim($text));
        if ($text === '' || preg_match('/^(\s*\d{1,4}\s*(w|d|h|m|min)\s*)+$/', $text) !== 1) {
            return null;
        }
        preg_match_all('/(\d{1,4})\s*(min|w|d|h|m)/', $text, $parts, PREG_SET_ORDER);
        $seconds = 0;
        foreach ($parts as [, $amount, $unit]) {
            $seconds += (int) $amount * match ($unit) {
                'w' => 604800,
                'd' => 86400,
                'h' => 3600,
                default => 60,
            };
        }

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * Up to $count distinct entries, each equally likely (partial
     * Fisher–Yates shuffle with the CSPRNG).
     *
     * @param list<string> $entries
     * @return list<string>
     */
    public static function pick(array $entries, int $count): array
    {
        // Snowflakes used as array keys come back as integers.
        $entries = array_values(array_unique(array_map('strval', $entries)));
        $count = min($count, count($entries));
        for ($i = 0; $i < $count; $i++) {
            $j = random_int($i, count($entries) - 1);
            [$entries[$i], $entries[$j]] = [$entries[$j], $entries[$i]];
        }

        return array_slice($entries, 0, $count);
    }

    /**
     * Requirement the member does not meet, or null.
     *
     * @param array<string, mixed> $giveaway
     * @param list<string> $memberRoles from the signed interaction
     */
    public function missingRequirement(array $giveaway, string $discordUserId, array $memberRoles): ?string
    {
        $requirement = (string) $giveaway['requirement'];
        if ($requirement === 'role') {
            return in_array((string) $giveaway['requirement_role_id'], $memberRoles, true) ? null : 'role';
        }
        if ($requirement !== 'linked' && $requirement !== 'active_service') {
            return null;
        }
        $user = $this->context->linkedUser($discordUserId);
        if ($user === null) {
            return 'linked';
        }
        if ($requirement === 'active_service' && $this->db->fetchValue("SELECT 1 FROM `nx_services` WHERE `user_id` = ? AND `status` = 'active' LIMIT 1", [$user->id]) === null) {
            return 'active_service';
        }

        return null;
    }

    /** Starts a scheduled giveaway (posts its message). */
    private function start(int $id): bool
    {
        $now = $this->clock->nowString();
        $started = $this->db->run(
            "UPDATE `nx_discord_giveaways` SET `status` = 'running', `updated_at` = ? WHERE `id` = ? AND `status` = 'scheduled' AND (`starts_at` IS NULL OR `starts_at` <= ?)",
            [$now, $id, $now],
        )->rowCount() === 1;
        if ($started) {
            $this->sync($id, true);
        }

        return $started;
    }

    /**
     * Entries that may still win: not drawn before and – for "linked" and
     * "active service" – still meeting the requirement now.
     *
     * @param array<string, mixed> $giveaway
     * @return array<string, int|null> Discord user ID => linked panel account
     */
    private function candidates(array $giveaway): array
    {
        $rows = $this->db->fetchAll(
            "SELECT e.`discord_user_id`, u.`id` AS `user_id`,
                (SELECT COUNT(*) FROM `nx_services` s WHERE s.`user_id` = u.`id` AND s.`status` = 'active') AS `active_services`
             FROM `nx_discord_giveaway_entries` e
             LEFT JOIN `nx_discord_links` l ON l.`discord_id` = e.`discord_user_id`
             LEFT JOIN `nx_users` u ON u.`id` = l.`user_id` AND u.`status` = 'active'
             WHERE e.`giveaway_id` = ?
               AND NOT EXISTS (SELECT 1 FROM `nx_discord_giveaway_winners` w WHERE w.`giveaway_id` = e.`giveaway_id` AND w.`discord_user_id` = e.`discord_user_id`)
             ORDER BY e.`id`",
            [(int) $giveaway['id']],
        );
        $candidates = [];
        foreach ($rows as $row) {
            $userId = $row['user_id'] !== null ? (int) $row['user_id'] : null;
            if (($giveaway['requirement'] === 'linked' && $userId === null)
                || ($giveaway['requirement'] === 'active_service' && ($userId === null || (int) $row['active_services'] === 0))) {
                continue;
            }
            $candidates[(string) $row['discord_user_id']] = $userId;
        }

        return $candidates;
    }

    /**
     * Posts the winner announcement; it mentions (pings) exactly the winners.
     *
     * @param array<string, mixed> $giveaway
     * @param list<string> $winners
     */
    private function announce(array $giveaway, array $winners, int $round, bool $reroll): void
    {
        if (!$this->messenger->available()) {
            return;
        }
        $language = $this->context->channelLanguage();
        $mentions = implode(', ', array_map(static fn (string $user): string => '<@' . $user . '>', $winners));
        $replace = ['mentions' => $mentions, 'prize' => BotContext::escape((string) $giveaway['prize']), 'id' => (int) $giveaway['id']];
        $content = $reroll
            ? $this->context->t($language, '🎉 New winner of **:prize** (giveaway #:id): :mentions – congratulations!', $replace)
            : $this->context->t($language, '🎉 Congratulations :mentions! You won **:prize** (giveaway #:id).', $replace);
        $this->messenger->publish(self::KIND_WINNERS, $giveaway['id'] . '-' . $round, (string) $giveaway['channel_id'], [
            'content' => $content,
            'allowed_mentions' => ['users' => $winners],
        ]);
    }

    /**
     * @param array<string, mixed> $giveaway
     */
    private function isOpen(array $giveaway): bool
    {
        return $giveaway['status'] === 'running' && (string) $giveaway['ends_at'] > $this->clock->nowString();
    }

    private static function parseUtc(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private static function timestamp(string $utc): int
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
    }
}
