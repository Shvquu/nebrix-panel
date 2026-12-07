<?php

declare(strict_types=1);

namespace Nebrix\Discord\Tickets;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Integration\Discord\DiscordClient;
use Nebrix\Integration\Discord\DiscordRateLimited;
use Nebrix\Integration\IntegrationException;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Queue\JobQueue;
use Nebrix\Queue\PermanentJobFailure;
use Nebrix\Support\TicketRepository;
use Psr\Log\LoggerInterface;

/**
 * Keeps the private Discord thread of a ticket in step with the ticket in
 * the panel (the single source of truth): opens the thread, mirrors panel
 * messages into it (staff answers, customer replies from the web, e-mail
 * or the Reply button), archives and locks it when the ticket is closed
 * and reopens it when the ticket is answered again.
 *
 * Every Discord call runs in the queue job "discord.ticket"; messages in
 * the thread go through DiscordMessenger (posted once, edited in place).
 * Internal data never leaves the panel: only the ticket's own messages are
 * mirrored, staff appear as "<brand> Support" like in the customer area.
 */
class TicketSync
{
    public const JOB = 'discord.ticket';

    /** Discord limit for the message of an embed, with room for "…". */
    private const EMBED_TEXT = 3900;

    public function __construct(
        private readonly TicketThreads $threads,
        private readonly TicketRepository $tickets,
        private readonly DiscordMessenger $messenger,
        private readonly DiscordClient $client,
        private readonly JobQueue $jobs,
        private readonly BotContext $context,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Queues a sync of the thread after a change of the ticket in the panel
     * (reply, close, reopen). Tickets without a Discord thread are ignored;
     * an unchanged ticket is not queued twice.
     */
    public function ticketChanged(int $ticketId): void
    {
        $thread = $this->threads->forTicket($ticketId);
        if ($thread === null || $thread['status'] !== 'open' || !$this->threads->enabled()) {
            return;
        }
        $state = $this->db->fetchOne(
            'SELECT t.`status`, t.`updated_at`, (SELECT MAX(m.`id`) FROM `nx_ticket_messages` m WHERE m.`ticket_id` = t.`id`) AS `last_message` FROM `nx_tickets` t WHERE t.`id` = ?',
            [$ticketId],
        );
        if ($state === null) {
            return;
        }
        $key = self::JOB . ':sync:' . $ticketId . ':' . substr(hash('sha256', $state['status'] . '|' . $state['updated_at'] . '|' . $state['last_message'] . '|' . ($thread['closed_at'] ?? '')), 0, 16);
        $this->jobs->dispatch(self::JOB, ['action' => 'sync', 'ticket' => $ticketId], $key);
    }

    /** Queues the creation of the thread of a ticket opened in Discord. */
    public function queueOpen(int $ticketId): void
    {
        // A short delay: the member's answer must reach Discord before the job edits it.
        $this->jobs->dispatch(self::JOB, ['action' => 'open', 'ticket' => $ticketId], self::JOB . ':open:' . $ticketId, 5, $this->clock->now()->modify('+2 seconds'));
    }

    /** ✅ under a thread message that was added to the ticket. */
    public function queueReaction(string $channelId, string $messageId): void
    {
        $this->jobs->dispatch(self::JOB, ['action' => 'react', 'channel' => $channelId, 'message' => $messageId], self::JOB . ':react:' . $messageId);
    }

    /**
     * A short answer of the bot to a member's message in a ticket thread
     * (e.g. why it was not added to the ticket).
     */
    public function notice(string $threadId, string $messageId, string $text): void
    {
        $this->messenger->publish('ticket_notice', $messageId, $threadId, [
            'content' => mb_substr($text, 0, 1900),
            'message_reference' => ['message_id' => $messageId, 'fail_if_not_exists' => false],
        ]);
    }

    /**
     * Scheduler: threads behind the panel (changes without an immediate
     * trigger, e.g. a customer reply on the web) and expired interaction
     * tokens.
     *
     * @return array<string, array{0: int, 1: callable(): string}>
     */
    public function tasks(): array
    {
        return [
            'discord.ticket_threads' => [5, function (): string {
                $queued = 0;
                if ($this->threads->enabled()) {
                    foreach ($this->threads->outOfSync() as $ticketId) {
                        $this->ticketChanged($ticketId);
                        $queued++;
                    }
                    // Unlinked or blocked: the old Discord account leaves the thread.
                    foreach ($this->threads->withUnlinkedMember() as $ticketId) {
                        $this->jobs->dispatch(self::JOB, ['action' => 'sync', 'ticket' => $ticketId], self::JOB . ':detach:' . $ticketId);
                        $queued++;
                    }
                }

                return sprintf('%d ticket thread(s) checked, %d expired interaction token(s) removed', $queued, $this->threads->pruneTokens());
            }],
        ];
    }

    /**
     * Job: creates the private thread, adds the member, posts the first
     * message and tells the member where the thread is.
     */
    public function open(int $ticketId): void
    {
        $thread = $this->threads->forTicket($ticketId);
        $ticket = $this->tickets->find($ticketId);
        if ($thread === null || $ticket === null || $thread['status'] === 'failed') {
            return;
        }
        $token = $this->context->botToken();
        $threadId = $thread['thread_id'] !== null ? (string) $thread['thread_id'] : null;

        $this->discord(function () use ($ticketId, $thread, $token, &$threadId): void {
            if ($threadId === null) {
                $created = $this->client->botRequest($token, 'POST', '/channels/' . DiscordClient::snowflake((string) $thread['channel_id']) . '/threads', [
                    'name' => 'ticket-' . $ticketId,
                    'type' => 12,
                    'invitable' => false,
                    'auto_archive_duration' => 10080,
                ], [200, 201], 'Support ticket #' . $ticketId);
                $threadId = DiscordClient::snowflake((string) ($created['id'] ?? ''));
                $this->threads->update($ticketId, ['thread_id' => $threadId]);
            }
            $this->client->botRequest($token, 'PUT', '/channels/' . $threadId . '/thread-members/' . DiscordClient::snowflake((string) $thread['discord_user_id']), null, [204]);
        }, $ticketId);
        if ($threadId === null) {
            return;
        }

        $this->threads->update($ticketId, ['status' => 'open', 'last_error' => null, 'synced_message_id' => (int) ($this->tickets->firstMessageId($ticketId) ?? 0)]);
        $this->publishHeader($ticket, $threadId, (string) $thread['discord_user_id'], false);
        $this->log($ticket, 'opened');
        $this->answerMember($ticketId, $this->context->t($this->context->channelLanguage(), 'Your ticket #:id is open. Continue in your private thread: :thread', ['id' => $ticketId, 'thread' => '<#' . $threadId . '>']));

        // Messages added in the meantime (e.g. from the customer area).
        $this->sync($ticketId);
    }

    /**
     * Job: mirrors new panel messages, reopens or closes the thread.
     */
    public function sync(int $ticketId): void
    {
        $thread = $this->threads->forTicket($ticketId);
        $ticket = $this->tickets->find($ticketId);
        if ($thread === null || $ticket === null || $thread['status'] !== 'open' || $thread['thread_id'] === null) {
            return;
        }
        $threadId = (string) $thread['thread_id'];
        $token = $this->context->botToken();
        $closed = $ticket['status'] === 'closed';
        $language = $this->context->channelLanguage();

        // Only while the Discord member is still the linked account of the
        // ticket owner: after an unlink, a relink or a block nothing more is
        // copied and the old account is removed from the thread.
        $member = (string) $thread['discord_user_id'];
        if ($this->context->linkedUser($member)?->id !== (int) $ticket['user_id']) {
            // First stop the sync for good, then remove the member.
            $this->threads->update($ticketId, ['status' => 'unlinked', 'last_error' => 'The Discord account is no longer linked with the ticket owner.']);
            $this->logger->info('Discord ticket thread detached', ['ticket' => $ticketId]);
            $this->discord(fn () => $this->client->botRequest($token, 'DELETE', '/channels/' . DiscordClient::snowflake($threadId) . '/thread-members/' . DiscordClient::snowflake($member), null, [204, 404], 'Ticket #' . $ticketId . ': Discord account no longer linked'), $ticketId);

            return;
        }

        if (!$closed && $thread['closed_at'] !== null) {
            $this->discord(fn () => $this->client->botRequest($token, 'PATCH', '/channels/' . DiscordClient::snowflake($threadId), ['archived' => false, 'locked' => false], [200], 'Ticket #' . $ticketId . ' reopened'), $ticketId);
            $this->threads->update($ticketId, ['closed_at' => null]);
            $thread['closed_at'] = null;
            $this->publishHeader($ticket, $threadId, (string) $thread['discord_user_id'], false);
            $this->messenger->publish('ticket_event', $ticketId . ':reopened:' . $this->clock->now()->format('YmdHis'), $threadId, ['embeds' => [[
                'description' => '🔓 ' . $this->context->t($language, 'This ticket has been reopened.'),
                'color' => $this->context->color(),
            ]]]);
        }

        $last = (int) $thread['synced_message_id'];
        $first = (int) ($this->tickets->firstMessageId($ticketId) ?? 0);
        $inbound = array_map('intval', array_column($this->db->fetchAll('SELECT `ticket_message_id` FROM `nx_discord_ticket_inbound` WHERE `ticket_id` = ? AND `ticket_message_id` IS NOT NULL', [$ticketId]), 'ticket_message_id'));
        foreach ($this->tickets->messages($ticketId) as $message) {
            $id = (int) $message['id'];
            if ($id <= $last) {
                continue;
            }
            $last = $id;
            // The opening message is part of the thread header; messages
            // written in the thread are already there.
            if ($id === $first || in_array($id, $inbound, true)) {
                continue;
            }
            $this->messenger->publish('ticket_message', (string) $id, $threadId, ['embeds' => [$this->messageEmbed($ticket, $message, $language)]]);
        }
        $this->threads->update($ticketId, ['synced_message_id' => $last, 'synced_at' => (string) $ticket['updated_at']]);

        if ($closed && $thread['closed_at'] === null) {
            $this->publishHeader($ticket, $threadId, (string) $thread['discord_user_id'], true);
            $this->messenger->publish('ticket_event', $ticketId . ':closed:' . preg_replace('/\D/', '', (string) ($ticket['closed_at'] ?? $this->clock->nowString())), $threadId, ['embeds' => [[
                'description' => '🔒 ' . $this->context->t($language, 'This ticket has been closed. If you need more help, reply in the customer area to reopen it or open a new ticket.'),
                'color' => 0x99AAB5,
            ]]]);
            $this->log($ticket, 'closed');
            // The answers and the closing note go out before the thread is locked.
            $waiting = (int) $this->db->fetchValue(
                "SELECT COUNT(*) FROM `nx_discord_messages` WHERE `channel_id` = ? AND `status` IN ('pending', 'deleting') AND `updated_at` > ?",
                [$threadId, $this->clock->now()->modify('-10 minutes')->format('Y-m-d H:i:s')],
            );
            if ($waiting > 0) {
                throw new RetryLaterException('Waiting for the messages of the ticket thread.', 5);
            }
            $this->discord(fn () => $this->client->botRequest($token, 'PATCH', '/channels/' . DiscordClient::snowflake($threadId), ['archived' => true, 'locked' => true], [200], 'Ticket #' . $ticketId . ' closed'), $ticketId);
            $this->threads->update($ticketId, ['closed_at' => $this->clock->nowString()]);
        }
    }

    /** Job: ✅ reaction under a message that was added to the ticket. */
    public function react(string $channelId, string $messageId): void
    {
        $this->discord(fn () => $this->client->botRequest(
            $this->context->botToken(),
            'PUT',
            '/channels/' . DiscordClient::snowflake($channelId) . '/messages/' . DiscordClient::snowflake($messageId) . '/reactions/' . rawurlencode('✅') . '/@me',
            null,
            [204],
        ), null);
    }

    /**
     * The job failed for good: for a new thread the member learns that the
     * ticket exists anyway (and where), staff see the error in
     * Admin → Discord → Tickets.
     */
    public function failed(string $action, int $ticketId, string $error): void
    {
        $this->logger->error('Discord ticket job failed', ['action' => $action, 'ticket' => $ticketId, 'error' => $error]);
        if ($ticketId <= 0 || $this->threads->forTicket($ticketId) === null) {
            return;
        }
        $this->threads->update($ticketId, ['last_error' => mb_substr($error, 0, 500)] + ($action === 'open' ? ['status' => 'failed'] : []));
        if ($action === 'open') {
            $this->answerMember($ticketId, $this->context->t($this->context->channelLanguage(), 'Your ticket #:id was created, but the private thread could not be opened. Please continue in the customer area: :url', [
                'id' => $ticketId,
                'url' => '<' . $this->context->url('/tickets/' . $ticketId) . '>',
            ]));
        }
    }

    /**
     * The message with the "Open a ticket" button.
     *
     * @return array<string, mixed>
     */
    public function panelMessage(): array
    {
        $language = $this->context->channelLanguage();

        return [
            'embeds' => [[
                'title' => mb_substr($this->context->t($language, ':brand support', ['brand' => $this->context->brand()]), 0, 256),
                'description' => $this->context->t($language, 'Do you need help with one of your services or your invoices? Open a ticket: our team answers in a private thread that only you and the support team can see. You can follow the ticket in the customer area as well.')
                    . "\n\n" . $this->context->t($language, 'Your Discord account must be linked with your customer account (Account → Communication).'),
                'color' => $this->context->color(),
            ]],
            'components' => [['type' => 1, 'components' => [
                ['type' => 2, 'style' => 1, 'custom_id' => 'ticket:open', 'label' => $this->context->t($language, 'Open a ticket'), 'emoji' => ['name' => '🎫']],
            ]]],
        ];
    }

    /**
     * The first message of the thread: subject, opening message, buttons.
     *
     * @param array<string, mixed> $ticket
     */
    private function publishHeader(array $ticket, string $threadId, string $memberId, bool $closed): void
    {
        $language = $this->context->channelLanguage();
        $id = (int) $ticket['id'];
        $first = $this->db->fetchValue('SELECT `message` FROM `nx_ticket_messages` WHERE `ticket_id` = ? ORDER BY `id` LIMIT 1', [$id]);
        $role = $this->threads->staffRole();
        $mentions = '<@' . $memberId . '>' . ($role !== '' ? ' <@&' . $role . '>' : '');
        $buttons = [];
        if (!$closed) {
            $buttons[] = ['type' => 2, 'style' => 1, 'custom_id' => 'ticket:reply:' . $id, 'label' => $this->context->t($language, 'Reply'), 'emoji' => ['name' => '✉️']];
            $buttons[] = ['type' => 2, 'style' => 4, 'custom_id' => 'ticket:close:' . $id, 'label' => $this->context->t($language, 'Close'), 'emoji' => ['name' => '🔒']];
        }
        $buttons[] = ['type' => 2, 'style' => 5, 'url' => $this->context->url('/tickets/' . $id), 'label' => $this->context->t($language, 'Open in the customer area')];

        $this->messenger->publish('ticket_thread', (string) $id, $threadId, [
            'content' => $mentions,
            // The member and the support role are notified once (edits never notify again).
            'allowed_mentions' => ['users' => [$memberId], 'roles' => $role !== '' ? [$role] : []],
            'embeds' => [[
                'title' => mb_substr($this->context->t($language, 'Ticket #:id', ['id' => $id]) . ': ' . BotContext::escape((string) $ticket['subject']), 0, 256),
                'url' => $this->context->url('/tickets/' . $id),
                'description' => self::cut(BotContext::escape((string) $first)),
                'color' => $closed ? 0x99AAB5 : $this->context->color(),
                'footer' => ['text' => $closed
                    ? $this->context->t($language, 'This ticket is closed.')
                    : $this->context->t($language, 'Answer with the Reply button. The support team also answers in the customer area; answers appear here.')],
            ]],
            'components' => [['type' => 1, 'components' => $buttons]],
        ]);
    }

    /**
     * @param array<string, mixed> $ticket
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function messageEmbed(array $ticket, array $message, string $language): array
    {
        $staff = (bool) $message['is_staff'];
        $sources = ['email' => 'via e-mail', 'api' => 'via API', 'discord' => 'via Discord', 'web' => 'via the customer area'];
        $source = $sources[(string) ($message['source'] ?? 'web')] ?? $sources['web'];
        $created = new DateTimeImmutable((string) $message['created_at'], new DateTimeZone('UTC'));

        return [
            // Staff are shown like in the customer area: as the support team, not by name.
            'author' => ['name' => mb_substr($staff ? $this->context->t($language, ':brand support', ['brand' => $this->context->brand()]) : $this->context->t($language, 'Customer'), 0, 256)],
            'description' => self::cut(BotContext::escape((string) $message['message']), $this->context->url('/tickets/' . (int) $ticket['id']), $this->context->t($language, 'Read the full message in the customer area')),
            'color' => $staff ? $this->context->color() : 0x99AAB5,
            'footer' => ['text' => $this->context->t($language, 'Ticket #:id', ['id' => (int) $ticket['id']]) . ' · ' . $this->context->t($language, $source)],
            'timestamp' => $created->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @param array<string, mixed> $ticket
     */
    private function log(array $ticket, string $event): void
    {
        $channel = $this->threads->logChannel();
        if ($channel === '') {
            return;
        }
        $language = $this->context->channelLanguage();
        $id = (int) $ticket['id'];
        $text = $event === 'opened' ? 'Ticket #:id opened in Discord: :subject' : 'Ticket #:id closed: :subject';
        $ref = $id . ':' . $event . ($event === 'closed' ? ':' . preg_replace('/\D/', '', (string) ($ticket['closed_at'] ?? $this->clock->nowString())) : '');
        $this->messenger->publish('ticket_log', $ref, $channel, [
            'content' => ($event === 'opened' ? '🎫 ' : '🔒 ') . $this->context->t($language, $text, ['id' => $id, 'subject' => BotContext::escape(mb_substr((string) $ticket['subject'], 0, 200))])
                . ' – <' . $this->context->url('/admin/tickets/' . $id) . '>',
        ]);
    }

    /** Updates the private answer the member got when opening the ticket. */
    private function answerMember(int $ticketId, string $text): void
    {
        $thread = $this->threads->forTicket($ticketId);
        $token = $thread['interaction_token'] ?? null;
        if (!is_string($token) || $token === '') {
            return;
        }
        // The token is only needed once.
        $this->threads->update($ticketId, ['interaction_token' => null]);
        try {
            $this->client->editOriginalResponse($this->context->applicationId(), $token, ['content' => $text, 'components' => []]);
        } catch (IntegrationException $exception) {
            // Expired (15 minutes) or answered too early: the thread exists anyway.
            $this->logger->notice('Discord ticket answer could not be updated', ['ticket' => $ticketId, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Runs Discord calls of a job: rate limits are retried later, refusals
     * (4xx) are not retried, the error is kept with the thread.
     *
     * @param callable(): mixed $call
     */
    private function discord(callable $call, ?int $ticketId): void
    {
        try {
            $call();
        } catch (DiscordRateLimited $limited) {
            throw new RetryLaterException('Discord rate limit.', max(1, (int) ceil($limited->retryAfter)));
        } catch (IntegrationException $exception) {
            $status = (int) $exception->httpStatus();
            if ($ticketId !== null) {
                $this->threads->update($ticketId, ['last_error' => mb_substr($exception->getMessage(), 0, 500)]);
            }
            if ($status >= 400 && $status < 500) {
                throw new PermanentJobFailure($exception->getMessage(), 0, $exception);
            }

            throw $exception;
        }
    }

    private static function cut(string $text, ?string $url = null, string $more = ''): string
    {
        $text = trim($text) !== '' ? $text : '–';
        if (mb_strlen($text) <= self::EMBED_TEXT) {
            return $text;
        }

        // No dangling escape character at the cut.
        return rtrim(mb_substr($text, 0, self::EMBED_TEXT), " \n\\") . ' …' . ($url !== null ? "\n\n[" . $more . '](' . $url . ')' : '');
    }
}
