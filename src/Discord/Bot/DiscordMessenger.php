<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Integration\Discord\DiscordClient;
use Nebrix\Integration\Discord\DiscordRateLimited;
use Nebrix\Integration\IntegrationException;
use Nebrix\Queue\JobQueue;
use Nebrix\Queue\PermanentJobFailure;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Settings\SettingsRepository;

/**
 * Messages the bot keeps in channels (nx_discord_messages): one row per
 * (kind, ref, channel). publish() stores the wanted content and queues a
 * delivery; the job posts the message the first time and edits it after
 * that, so news, changelogs, the status board or a giveaway are never
 * posted twice and always show their latest state. remove() deletes it.
 *
 * Deliveries run in the job queue: Discord rate limits are retried, a
 * message deleted by hand in Discord is posted again on the next change.
 */
final class DiscordMessenger
{
    public const JOB = 'discord.message';

    /** Prefix of last_error for deliveries that may be retried. */
    private const TEMPORARY = 'temporary: ';

    public function __construct(
        private readonly Connection $db,
        private readonly JobQueue $jobs,
        private readonly Clock $clock,
        private readonly DiscordClient $client,
        private readonly SettingsRepository $settings,
        private readonly BotTokenStatus $tokenStatus,
    ) {
    }

    /** A bot token and a server are configured. */
    public function available(): bool
    {
        return $this->settings->string('discord.bot_token') !== '' && $this->settings->string('discord.guild_id') !== '';
    }

    /**
     * Stores the wanted content of a message and queues its delivery when
     * it changed. Returns the row ID.
     *
     * @param array<string, mixed> $message content, embeds, components, allowed_mentions
     */
    public function publish(string $kind, string $ref, string $channelId, array $message): int
    {
        DiscordClient::snowflake($channelId);
        if (preg_match('/^[a-z0-9_]{1,40}$/', $kind) !== 1 || $ref === '' || mb_strlen($ref) > 64) {
            throw new \InvalidArgumentException('Invalid Discord message reference.');
        }
        $json = json_encode(DiscordClient::safeMessage($message), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = hash('sha256', $json);
        $now = $this->clock->nowString();

        $row = $this->row($kind, $ref, $channelId);
        if ($row === null) {
            $id = $this->db->insert('nx_discord_messages', [
                'kind' => $kind, 'ref' => $ref, 'channel_id' => $channelId, 'payload' => $json, 'payload_hash' => $hash,
                'revision' => 1, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->queue($id, 1);

            return $id;
        }
        $id = (int) $row['id'];
        if ($row['payload_hash'] === $hash && in_array($row['status'], ['sent', 'pending'], true)) {
            return $id;
        }
        $revision = (int) $row['revision'] + 1;
        $this->db->update('nx_discord_messages', ['payload' => $json, 'payload_hash' => $hash, 'revision' => $revision, 'status' => 'pending', 'last_error' => null, 'updated_at' => $now], ['id' => $id]);
        $this->queue($id, $revision);

        return $id;
    }

    /** Deletes the message(s) of a record from Discord (all channels when $channelId is null). */
    public function remove(string $kind, string $ref, ?string $channelId = null): void
    {
        $params = [$kind, $ref];
        $sql = "SELECT `id`, `revision` FROM `nx_discord_messages` WHERE `kind` = ? AND `ref` = ? AND `status` <> 'deleted'";
        if ($channelId !== null) {
            $sql .= ' AND `channel_id` = ?';
            $params[] = $channelId;
        }
        foreach ($this->db->fetchAll($sql, $params) as $row) {
            $revision = (int) $row['revision'] + 1;
            $this->db->update('nx_discord_messages', ['status' => 'deleting', 'revision' => $revision, 'updated_at' => $this->clock->nowString()], ['id' => (int) $row['id']]);
            $this->queue((int) $row['id'], $revision);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function row(string $kind, string $ref, string $channelId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_discord_messages` WHERE `kind` = ? AND `ref` = ? AND `channel_id` = ?', [$kind, $ref, $channelId]);
    }

    /**
     * The row of a message Discord knows (to find the record behind a
     * reaction or button).
     *
     * @return array<string, mixed>|null
     */
    public function byMessageId(string $messageId): ?array
    {
        return Interaction::isSnowflake($messageId)
            ? $this->db->fetchOne("SELECT * FROM `nx_discord_messages` WHERE `message_id` = ? AND `status` <> 'deleted'", [$messageId])
            : null;
    }

    /**
     * Delivers the current state of a row (called by the job).
     */
    public function deliver(int $id): void
    {
        $row = $this->db->fetchOne('SELECT * FROM `nx_discord_messages` WHERE `id` = ?', [$id]);
        if ($row === null || in_array($row['status'], ['deleted', 'failed'], true)) {
            return;
        }
        $token = $this->settings->string('discord.bot_token');
        if ($this->tokenStatus->isRefused($token)) {
            // Delivered by retryFailed() once the token is replaced.
            $this->markTemporaryFailure($id, 'Discord refused the bot token (401).');

            return;
        }
        $channel = (string) $row['channel_id'];
        $messageId = $row['message_id'] !== null ? (string) $row['message_id'] : null;

        try {
            if ($row['status'] === 'deleting') {
                if ($messageId !== null) {
                    $this->client->deleteMessage($token, $channel, $messageId);
                }
                // Forget the old message: publishing the same content again posts a new one.
                $this->db->update('nx_discord_messages', ['status' => 'deleted', 'message_id' => null, 'sent_hash' => null, 'updated_at' => $this->clock->nowString()], ['id' => $id]);

                return;
            }
            if ($row['sent_hash'] === $row['payload_hash'] && $messageId !== null) {
                $this->db->update('nx_discord_messages', ['status' => 'sent'], ['id' => $id]);

                return;
            }
            $payload = json_decode((string) $row['payload'], true);
            $payload = is_array($payload) ? $payload : [];
            $result = $messageId !== null ? $this->client->editMessage($token, $channel, $messageId, $payload) : null;
            // First delivery, or the message was deleted in Discord: post it (again).
            $result ??= $this->client->createMessage($token, $channel, $payload);
            $newId = (string) ($result['id'] ?? '');
            $this->db->update('nx_discord_messages', [
                'message_id' => Interaction::isSnowflake($newId) ? $newId : $messageId,
                'sent_hash' => $row['payload_hash'],
                'last_error' => null,
                'updated_at' => $this->clock->nowString(),
            ], ['id' => $id]);
            // Only when nothing changed meanwhile: a newer revision (edit or
            // removal) keeps its state for its own queued job.
            $this->db->update('nx_discord_messages', ['status' => 'sent'], ['id' => $id, 'revision' => (int) $row['revision']]);
        } catch (DiscordRateLimited $limited) {
            throw new RetryLaterException('Discord rate limit.', max(1, (int) ceil($limited->retryAfter)));
        } catch (IntegrationException $exception) {
            $status = (int) $exception->httpStatus();
            $error = mb_substr($exception->getMessage(), 0, 500);
            if ($status === 401) {
                $this->tokenStatus->refused('messages', $token);
                $this->markTemporaryFailure($id, $error);

                throw new PermanentJobFailure($error, 0, $exception);
            }
            $this->db->update('nx_discord_messages', ['last_error' => $error, 'updated_at' => $this->clock->nowString()] + ($status >= 400 && $status < 500 ? ['status' => 'failed'] : []), ['id' => $id]);
            if ($status >= 400 && $status < 500) {
                // Missing access, unknown channel, invalid message: retrying cannot help.
                throw new PermanentJobFailure($error, 0, $exception);
            }

            throw $exception;
        }
    }

    /**
     * The delivery job of $revision gave up (temporary errors until the last
     * attempt). The row is marked failed – unless a newer revision is
     * already queued – and retryFailed() queues it again later.
     */
    public function deliveryFailed(int $id, ?int $revision, string $error): void
    {
        if ($revision === null) {
            return;
        }
        $this->db->run(
            "UPDATE `nx_discord_messages` SET `status` = 'failed', `last_error` = ?, `updated_at` = ? WHERE `id` = ? AND `revision` = ? AND `status` IN ('pending', 'deleting')",
            [self::TEMPORARY . mb_substr($error, 0, 480), $this->clock->nowString(), $id, $revision],
        );
    }

    /**
     * Queues deliveries again that failed for temporary reasons (Discord
     * unreachable, server errors) within the last two days, at most every
     * 15 minutes. Refusals (missing access, unknown channel) stay failed.
     *
     * @return int rows queued
     */
    public function retryFailed(int $limit = 50): int
    {
        if ($this->tokenStatus->isRefused()) {
            return 0;
        }
        $now = $this->clock->now();
        $rows = $this->db->fetchAll(
            "SELECT `id`, `revision`, `message_id` FROM `nx_discord_messages` WHERE `status` = 'failed' AND `last_error` LIKE ? AND `updated_at` < ? AND `created_at` > ? ORDER BY `id` LIMIT " . max(1, $limit),
            [self::TEMPORARY . '%', $now->modify('-15 minutes')->format('Y-m-d H:i:s'), $now->modify('-2 days')->format('Y-m-d H:i:s')],
        );
        foreach ($rows as $row) {
            $revision = (int) $row['revision'] + 1;
            $this->db->update('nx_discord_messages', ['status' => 'pending', 'revision' => $revision, 'updated_at' => $this->clock->nowString()], ['id' => (int) $row['id'], 'status' => 'failed']);
            $this->queue((int) $row['id'], $revision);
        }

        return count($rows);
    }

    private function markTemporaryFailure(int $id, string $error): void
    {
        $this->db->update('nx_discord_messages', ['status' => 'failed', 'last_error' => self::TEMPORARY . mb_substr($error, 0, 480), 'updated_at' => $this->clock->nowString()], ['id' => $id]);
    }

    private function queue(int $id, int $revision): void
    {
        $this->jobs->dispatch(self::JOB, ['id' => $id, 'rev' => $revision], self::JOB . ':' . $id . ':' . $revision);
    }
}
