<?php

declare(strict_types=1);

namespace Nebrix\Discord\Giveaways;

use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\ComponentHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;
use Nebrix\Security\RateLimiter;

/**
 * "Enter" / "Leave" buttons of a giveaway message (giveaway:enter:<id>,
 * giveaway:leave:<id>). The answer is only visible to the member.
 */
final class GiveawayButtons implements ComponentHandler
{
    public function __construct(
        private readonly BotContext $context,
        private readonly GiveawayService $giveaways,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function prefix(): string
    {
        return 'giveaway';
    }

    public function handle(Interaction $interaction): InteractionResponse
    {
        if (preg_match('/^giveaway:(enter|leave):(\d{1,18})$/', $interaction->customId(), $m) !== 1) {
            return InteractionResponse::message($this->context->t($interaction, 'This action is not available.'));
        }
        if (!$this->limiter->attempt('discord.giveaway:' . $interaction->userId, 20, 60)) {
            return InteractionResponse::message($this->context->t($interaction, 'Too many clicks. Please wait a moment.'));
        }
        $id = (int) $m[2];
        $result = $m[1] === 'enter' ? $this->giveaways->enter($id, $interaction) : $this->giveaways->leave($id, $interaction->userId);
        $giveaway = $this->giveaways->find($id);
        $prize = BotContext::escape((string) ($giveaway['prize'] ?? ''));
        $link = '<' . $this->context->url('/account/communication') . '>';

        return InteractionResponse::message(match ($result) {
            'joined' => $this->context->t($interaction, 'You are taking part in the giveaway for **:prize**. Good luck!', ['prize' => $prize]),
            'already' => $this->context->t($interaction, 'You are already taking part. To withdraw, click "Leave the giveaway".'),
            'left' => $this->context->t($interaction, 'You have withdrawn from the giveaway.'),
            'not_entered' => $this->context->t($interaction, 'You are not taking part in this giveaway.'),
            'linked' => $this->context->t($interaction, 'Only members with a linked customer account can take part. Link your Discord account in the customer area under Account → Communication: :url', ['url' => $link]),
            'active_service' => $this->context->t($interaction, 'Only customers with an active service can take part. Your linked account has no active service.'),
            'role' => $this->context->t($interaction, 'Only members with the role :role can take part.', ['role' => '<@&' . ($giveaway['requirement_role_id'] ?? '') . '>']),
            default => $this->context->t($interaction, 'This giveaway has ended.'),
        });
    }
}
