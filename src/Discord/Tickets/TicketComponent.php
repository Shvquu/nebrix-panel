<?php

declare(strict_types=1);

namespace Nebrix\Discord\Tickets;

use Nebrix\Audit\AuditLogger;
use Nebrix\Auth\User;
use Nebrix\Authorization\Permission;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\ComponentHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;
use Nebrix\Security\RateLimiter;
use Nebrix\Support\TicketNotifier;
use Nebrix\Support\TicketRepository;

/**
 * Buttons and forms of the Discord tickets (custom_id "ticket:…"):
 *
 * - ticket:open (panel button) → form ticket:create → panel ticket + thread
 * - ticket:reply:<id> → form ticket:answer:<id> → message in the ticket
 * - ticket:close:<id> → confirmation ticket:closeok:<id> → ticket closed
 *
 * Who may act is decided by the panel only: the linked account that owns
 * the ticket, or a linked staff account with tickets.reply (answer) or
 * tickets.manage (close). Discord roles never count. Creating and answering
 * use the same flood limits as the ticket form in the customer area.
 */
final class TicketComponent implements ComponentHandler
{
    public const SUBJECT_MAX = 120;
    public const MESSAGE_MAX = 2000;

    public function __construct(
        private readonly BotContext $context,
        private readonly TicketThreads $threads,
        private readonly TicketSync $sync,
        private readonly TicketRepository $tickets,
        private readonly TicketNotifier $notifier,
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
    ) {
    }

    public function prefix(): string
    {
        return 'ticket';
    }

    public function handle(Interaction $interaction): InteractionResponse
    {
        if (!$this->threads->enabled()) {
            return $this->say($interaction, 'This action is not available.');
        }
        $parts = explode(':', $interaction->customId(), 3);
        $action = $parts[1] ?? '';
        $id = isset($parts[2]) && ctype_digit($parts[2]) && strlen($parts[2]) < 19 ? (int) $parts[2] : 0;
        $form = $interaction->type === Interaction::MODAL;

        return match (true) {
            $action === 'open' && !$form => $this->openForm($interaction),
            $action === 'create' && $form => $this->create($interaction),
            $action === 'reply' && !$form && $id > 0 => $this->replyForm($interaction, $id),
            $action === 'answer' && $form && $id > 0 => $this->answer($interaction, $id),
            $action === 'close' && !$form && $id > 0 => $this->confirmClose($interaction, $id),
            $action === 'closeok' && !$form && $id > 0 => $this->close($interaction, $id),
            default => $this->say($interaction, 'This action is not available.'),
        };
    }

    private function openForm(Interaction $interaction): InteractionResponse
    {
        $user = $this->context->customer($interaction);
        if ($user === null) {
            return $this->notLinked($interaction);
        }
        if ($this->limiter->tooManyAttempts('ticket-create:' . $user->id, 5)) {
            return $this->say($interaction, 'You have opened several tickets in a short time. Please wait before opening another one.');
        }

        return InteractionResponse::modal('ticket:create', $this->context->t($interaction, 'Open a ticket'), [
            ['id' => 'subject', 'label' => $this->context->t($interaction, 'Subject'), 'style' => 1, 'min' => 3, 'max' => self::SUBJECT_MAX],
            ['id' => 'message', 'label' => $this->context->t($interaction, 'How can we help?'), 'style' => 2, 'min' => 10, 'max' => self::MESSAGE_MAX, 'placeholder' => $this->context->t($interaction, 'Describe your request. Never send passwords.')],
        ]);
    }

    private function create(Interaction $interaction): InteractionResponse
    {
        $user = $this->context->customer($interaction);
        if ($user === null) {
            return $this->notLinked($interaction);
        }
        $values = $interaction->formValues();
        $subject = trim((string) preg_replace('/\s+/u', ' ', $values['subject'] ?? ''));
        $message = trim($values['message'] ?? '');
        if (mb_strlen($subject) < 3 || mb_strlen($subject) > self::SUBJECT_MAX || mb_strlen($message) < 10 || mb_strlen($message) > self::MESSAGE_MAX) {
            return $this->say($interaction, 'Please enter a subject (3 to 120 characters) and a message (10 to 2000 characters).');
        }
        $channel = $this->threads->threadChannel();
        if ($channel === '') {
            return $this->say($interaction, 'Tickets in Discord are not set up yet. Please open your ticket in the customer area: :url', ['url' => '<' . $this->context->url('/tickets/create') . '>']);
        }
        // The same limit as the ticket form in the customer area.
        if (!$this->limiter->attempt('ticket-create:' . $user->id, 5, 3600)) {
            return $this->say($interaction, 'You have opened several tickets in a short time. Please wait before opening another one.');
        }

        $ticketId = $this->tickets->create($user->id, $subject, $message, null, 'normal', 'discord');
        $token = preg_match('/^[A-Za-z0-9._-]{20,500}$/', $interaction->token) === 1 ? $interaction->token : null;
        $this->threads->create($ticketId, $channel, $interaction->userId, $token);
        $this->sync->queueOpen($ticketId);

        return InteractionResponse::message(
            $this->context->t($interaction, 'Ticket #:id has been created. Your private thread is being opened …', ['id' => $ticketId]),
            true,
            ['components' => [$this->linkRow($interaction, $ticketId)]],
        );
    }

    private function replyForm(Interaction $interaction, int $ticketId): InteractionResponse
    {
        if ($this->actor($interaction, $ticketId, Permission::TICKETS_REPLY) === null) {
            return $this->say($interaction, 'Only the customer of this ticket and the support team can answer here.');
        }

        return InteractionResponse::modal('ticket:answer:' . $ticketId, $this->context->t($interaction, 'Reply to ticket #:id', ['id' => $ticketId]), [
            ['id' => 'message', 'label' => $this->context->t($interaction, 'Your reply'), 'style' => 2, 'min' => 2, 'max' => self::MESSAGE_MAX],
        ]);
    }

    private function answer(Interaction $interaction, int $ticketId): InteractionResponse
    {
        $actor = $this->actor($interaction, $ticketId, Permission::TICKETS_REPLY);
        if ($actor === null) {
            return $this->say($interaction, 'Only the customer of this ticket and the support team can answer here.');
        }
        [$ticket, $user, $staff] = $actor;
        $message = trim($interaction->formValues()['message'] ?? '');
        if (mb_strlen($message) < 2 || mb_strlen($message) > self::MESSAGE_MAX) {
            return $this->say($interaction, 'Please enter a reply of 2 to 2000 characters.');
        }
        if (!$staff && !$this->limiter->attempt('ticket-reply:' . $user->id, 30, 3600)) {
            return $this->say($interaction, 'You have sent many replies in a short time. Please wait a moment.');
        }

        $this->tickets->addMessage($ticketId, $user->id, $staff, $message, 'discord');
        if ($staff) {
            // Like a reply in the admin area: audit log and e-mail to the customer.
            $this->audit->log($user->id, 'ticket.replied', 'ticket', $ticketId, ['via' => 'discord']);
            $this->notifier->staffReplied($ticket);
        } else {
            $this->sync->ticketChanged($ticketId);
        }

        return $this->say($interaction, 'Your reply has been added to ticket #:id.', ['id' => $ticketId]);
    }

    private function confirmClose(Interaction $interaction, int $ticketId): InteractionResponse
    {
        $actor = $this->actor($interaction, $ticketId, Permission::TICKETS_MANAGE);
        if ($actor === null) {
            return $this->say($interaction, 'Only the customer of this ticket and the support team can close it.');
        }
        if ($actor[0]['status'] === 'closed') {
            return $this->say($interaction, 'This ticket is already closed.');
        }

        return InteractionResponse::message($this->context->t($interaction, 'Close ticket #:id? You can reopen it later by replying in the customer area.', ['id' => $ticketId]), true, ['components' => [['type' => 1, 'components' => [
            ['type' => 2, 'style' => 4, 'custom_id' => 'ticket:closeok:' . $ticketId, 'label' => $this->context->t($interaction, 'Close ticket')],
        ]]]]);
    }

    private function close(Interaction $interaction, int $ticketId): InteractionResponse
    {
        $actor = $this->actor($interaction, $ticketId, Permission::TICKETS_MANAGE);
        if ($actor === null) {
            return $this->say($interaction, 'Only the customer of this ticket and the support team can close it.');
        }
        [$ticket, $user, $staff] = $actor;
        if ($ticket['status'] !== 'closed') {
            $this->tickets->setStatus($ticketId, 'closed');
            if ($staff) {
                // Like closing in the admin area: audit log and e-mail to the customer.
                $this->audit->log($user->id, 'ticket.updated', 'ticket', $ticketId, ['status' => 'closed', 'via' => 'discord']);
                $this->notifier->closed($this->tickets->find($ticketId) ?? $ticket);
            } else {
                $this->sync->ticketChanged($ticketId);
            }
        }

        return InteractionResponse::update(['content' => $this->context->t($interaction, 'Ticket #:id has been closed.', ['id' => $ticketId]), 'components' => []]);
    }

    /**
     * The ticket and who acts on it: its owner (linked account) or linked
     * staff with $permission. Null for everybody else and for tickets
     * without a Discord thread.
     *
     * @return array{0: array<string, mixed>, 1: User, 2: bool}|null ticket, user, is staff
     */
    private function actor(Interaction $interaction, int $ticketId, string $permission): ?array
    {
        $ticket = $this->tickets->find($ticketId);
        if ($ticket === null || $this->threads->forTicket($ticketId) === null) {
            return null;
        }
        $customer = $this->context->customer($interaction);
        if ($customer !== null && $customer->id === (int) $ticket['user_id']) {
            return [$ticket, $customer, false];
        }
        $staff = $this->context->staff($interaction, $permission);

        return $staff !== null ? [$ticket, $staff, true] : null;
    }

    private function notLinked(Interaction $interaction): InteractionResponse
    {
        return $this->say($interaction, 'Your Discord account is not linked with a customer account yet. Link it in the customer area under Account → Communication: :url', ['url' => '<' . $this->context->url('/account/communication') . '>']);
    }

    /**
     * @return array<string, mixed>
     */
    private function linkRow(Interaction $interaction, int $ticketId): array
    {
        return ['type' => 1, 'components' => [['type' => 2, 'style' => 5, 'url' => $this->context->url('/tickets/' . $ticketId), 'label' => $this->context->t($interaction, 'Open in the customer area')]]];
    }

    /**
     * @param array<string, string|int|float> $replace
     */
    private function say(Interaction $interaction, string $text, array $replace = []): InteractionResponse
    {
        return InteractionResponse::message($this->context->t($interaction, $text, $replace));
    }
}
