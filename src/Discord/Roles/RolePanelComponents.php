<?php

declare(strict_types=1);

namespace Nebrix\Discord\Roles;

use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\ComponentHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;

/**
 * Buttons (rolepanel:<panel>:<role>) and select menus (rolepanel:<panel>)
 * of role panels. The role ID from the custom_id or the selection is only
 * used after it was found on that panel in the database.
 */
final class RolePanelComponents implements ComponentHandler
{
    public function __construct(
        private readonly BotContext $context,
        private readonly RolePanelService $panels,
    ) {
    }

    public function prefix(): string
    {
        return 'rolepanel';
    }

    public function handle(Interaction $interaction): InteractionResponse
    {
        $customId = $interaction->customId();
        if ($interaction->type === Interaction::COMPONENT && preg_match('/^rolepanel:(\d{1,18}):(\d{17,20})$/', $customId, $m) === 1) {
            return InteractionResponse::message($this->panels->toggle((int) $m[1], $m[2], $interaction));
        }
        if ($interaction->type === Interaction::COMPONENT && preg_match('/^rolepanel:(\d{1,18})$/', $customId, $m) === 1) {
            return InteractionResponse::message($this->panels->select((int) $m[1], $interaction->selectedValues(), $interaction));
        }

        return InteractionResponse::message($this->context->t($interaction, 'This action is not available.'));
    }
}
