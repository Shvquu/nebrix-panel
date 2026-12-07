<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

/**
 * Buttons, select menus and forms whose custom_id starts with
 * "<prefix>:" (e.g. "giveaway:join:12"). Register the class in
 * BotHandlers::components(). IDs in a custom_id come from Discord
 * unchanged but were written by the bot; still check every one against the
 * database (and the user's rights) before acting on it.
 */
interface ComponentHandler
{
    /** Lowercase letters, digits and "-", without the colon. */
    public function prefix(): string;

    /** Interaction::COMPONENT (button, select menu) or Interaction::MODAL (form). */
    public function handle(Interaction $interaction): InteractionResponse;
}
