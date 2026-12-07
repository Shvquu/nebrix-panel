<?php

declare(strict_types=1);

namespace Nebrix\Discord\Tickets;

use Nebrix\Audit\AuditLogger;
use Nebrix\Authorization\Gate;
use Nebrix\Authorization\Permission;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\GatewayEventHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Gateway\GatewaySession;
use Nebrix\Security\RateLimiter;
use Nebrix\Support\TicketNotifier;
use Nebrix\Support\TicketRepository;

/**
 * MESSAGE_CREATE in ticket threads (only with the setting
 * discord.message_content and the privileged intent): plain messages of
 * the ticket owner become customer replies, messages of linked staff with
 * tickets.reply become staff replies. Bots, webhooks, system messages and
 * other members are ignored. Each Discord message is added once; the bot
 * confirms it with ✅ or answers why it was not added. Attachments are not
 * downloaded: their Discord links are added as text lines.
 */
final class TicketThreadMessages implements GatewayEventHandler
{
    public const MAX_LENGTH = 4000;

    private const ATTACHMENT_HOSTS = ['cdn.discordapp.com', 'media.discordapp.net'];

    public function __construct(
        private readonly TicketThreads $threads,
        private readonly TicketSync $sync,
        private readonly TicketRepository $tickets,
        private readonly TicketNotifier $notifier,
        private readonly BotContext $context,
        private readonly Gate $gate,
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /** Message events are only useful with their text (the runner reconnects when the setting changes). */
    public function intents(): int
    {
        return $this->context->settings()->bool('discord.message_content') ? GatewaySession::INTENT_GUILD_MESSAGES : 0;
    }

    public function events(): array
    {
        return ['MESSAGE_CREATE'];
    }

    public function handle(string $event, array $data): void
    {
        if ($event !== 'MESSAGE_CREATE' || !$this->context->settings()->bool('discord.message_content') || !$this->threads->enabled()) {
            return;
        }
        $author = is_array($data['author'] ?? null) ? $data['author'] : [];
        // Bots (the panel's own bot included), webhooks and system messages (joins, pins …).
        if (($author['bot'] ?? false) === true || isset($data['webhook_id']) || !in_array((int) ($data['type'] ?? 0), [0, 19], true)) {
            return;
        }
        $channel = (string) ($data['channel_id'] ?? '');
        $messageId = (string) ($data['id'] ?? '');
        $authorId = (string) ($author['id'] ?? '');
        if (!Interaction::isSnowflake($channel) || !Interaction::isSnowflake($messageId) || !Interaction::isSnowflake($authorId)) {
            return;
        }
        $thread = $this->threads->forThread($channel);
        if ($thread === null || $thread['status'] !== 'open') {
            return;
        }
        $ticket = $this->tickets->find((int) $thread['ticket_id']);
        $user = $this->context->linkedUser($authorId);
        if ($ticket === null || $user === null) {
            return;
        }
        if ($user->id === (int) $ticket['user_id']) {
            $staff = false;
        } elseif ($user->roleIsStaff && $this->gate->allows($user, Permission::TICKETS_REPLY)) {
            $staff = true;
        } else {
            // Other members (e.g. of the support role without a panel permission) are not part of the ticket.
            return;
        }
        $language = $this->context->channelLanguage();

        if ($ticket['status'] === 'closed') {
            $this->sync->notice($channel, $messageId, $this->context->t($language, 'This ticket is closed, so your message was not added. Reply in the customer area to reopen it or open a new ticket.'));

            return;
        }
        $text = $this->text($data, $language);
        if ($text === '') {
            return;
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            $this->sync->notice($channel, $messageId, $this->context->t($language, 'This message is too long for the ticket (at most :max characters) and was not added. Please split it or answer in the customer area.', ['max' => self::MAX_LENGTH]));

            return;
        }
        // The same limit as replies in the customer area.
        if (!$staff && !$this->limiter->attempt('ticket-reply:' . $user->id, 30, 3600)) {
            $this->sync->notice($channel, $messageId, $this->context->t($language, 'You have sent many replies in a short time. This message was not added to the ticket. Please wait a moment.'));

            return;
        }

        $ticketId = (int) $ticket['id'];
        $added = $this->db->transaction(function () use ($messageId, $ticketId, $user, $staff, $text): bool {
            // A message delivered twice (gateway resume) is added once.
            $claimed = $this->db->run('INSERT IGNORE INTO `nx_discord_ticket_inbound` (`discord_message_id`, `ticket_id`, `created_at`) VALUES (?, ?, ?)', [$messageId, $ticketId, $this->clock->nowString()])->rowCount();
            if ($claimed === 0) {
                return false;
            }
            $id = $this->tickets->addMessage($ticketId, $user->id, $staff, $text, 'discord');
            $this->db->update('nx_discord_ticket_inbound', ['ticket_message_id' => $id], ['discord_message_id' => $messageId]);

            return true;
        });
        if (!$added) {
            return;
        }
        if ($staff) {
            $this->audit->log($user->id, 'ticket.replied', 'ticket', $ticketId, ['via' => 'discord']);
            $this->notifier->staffReplied($ticket);
        } else {
            $this->sync->ticketChanged($ticketId);
        }
        $this->sync->queueReaction($channel, $messageId);
    }

    /**
     * The message text plus the links of its attachments (not downloaded;
     * Discord links expire after a while).
     *
     * @param array<string, mixed> $data
     */
    private function text(array $data, string $language): string
    {
        $text = trim((string) ($data['content'] ?? ''));
        $lines = [];
        foreach (is_array($data['attachments'] ?? null) ? array_slice($data['attachments'], 0, 10) : [] as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $url = (string) ($attachment['url'] ?? '');
            $parts = parse_url($url);
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !in_array($parts['host'] ?? '', self::ATTACHMENT_HOSTS, true) || isset($parts['user']) || isset($parts['port']) || strlen($url) > 1000) {
                continue;
            }
            $name = mb_substr((string) preg_replace('/[^\p{L}\p{N}._ -]/u', '_', (string) ($attachment['filename'] ?? 'file')), 0, 100);
            $lines[] = '- ' . $name . ': ' . $url;
        }
        if ($lines !== []) {
            $text .= ($text !== '' ? "\n\n" : '') . $this->context->t($language, 'Attachments (Discord links, valid for a limited time):') . "\n" . implode("\n", $lines);
        }

        return $text;
    }
}
