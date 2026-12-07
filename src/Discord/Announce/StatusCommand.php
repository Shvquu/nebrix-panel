<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\Command\AccountCommand;
use Nebrix\Discord\Bot\CommandHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;
use Nebrix\Status\StatusService;

/** /status – the current state of the status page (everyone, ephemeral). */
final class StatusCommand implements CommandHandler
{
    public function __construct(
        private readonly BotContext $context,
        private readonly StatusService $status,
        private readonly StatusMessages $messages,
    ) {
    }

    public function enabled(): bool
    {
        return true;
    }

    public function definition(): array
    {
        return [
            'name' => 'status', 'type' => 1, 'dm_permission' => false,
            'description' => 'Current state of our services',
            'description_localizations' => ['de' => 'Aktueller Zustand unserer Dienste'],
        ];
    }

    public function handle(Interaction $interaction): InteractionResponse
    {
        $language = $interaction->language();

        return InteractionResponse::embeds(
            [$this->messages->summaryEmbed($this->status->overview(), $language)],
            true,
            [AccountCommand::linkRow($this->context->t($language, 'Open the status page'), $this->context->url('/status'))],
        );
    }
}
