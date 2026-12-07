<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot\Command;

use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\CommandHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;

/**
 * /link – shows whether the Discord account is linked and where to link
 * it. The link itself only happens in the customer area (OAuth2), never
 * from Discord.
 */
final class LinkCommand implements CommandHandler
{
    public function __construct(private readonly BotContext $context)
    {
    }

    public function enabled(): bool
    {
        return $this->context->settings()->bool('discord.enabled');
    }

    public function definition(): array
    {
        return [
            'name' => 'link', 'type' => 1, 'dm_permission' => false,
            'description' => 'Link your Discord account with your customer account',
            'name_localizations' => ['de' => 'verknuepfen'],
            'description_localizations' => ['de' => 'Discord-Konto mit Ihrem Kundenkonto verknüpfen'],
        ];
    }

    public function handle(Interaction $interaction): InteractionResponse
    {
        $url = $this->context->url('/account/communication');
        $user = $this->context->customer($interaction);
        $text = $user !== null
            ? $this->context->t($interaction, 'Your Discord account is linked with your customer account. You can remove the link in the customer area.')
            : $this->context->t($interaction, 'Sign in to the customer area and link your Discord account under Account → Communication.');

        return InteractionResponse::message($text, true, ['components' => [AccountCommand::linkRow($this->context->t($interaction, 'Open the customer area'), $url)]]);
    }
}
