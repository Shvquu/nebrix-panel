<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

/**
 * Supplies the bot status ("Watching …") shown by the gateway worker. The
 * first provider in BotHandlers::presence() that returns a value wins; the
 * fixed text of the setting discord.presence_text overrides all of them.
 */
interface PresenceProvider
{
    /**
     * @return array{text: string, status: string}|null status: online, idle, dnd
     */
    public function presence(): ?array;
}
