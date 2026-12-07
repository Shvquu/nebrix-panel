<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

/**
 * A slash command. Register the class in BotHandlers::commands().
 *
 * Authorization happens here, on the server: a command that shows account
 * data asks BotContext::customer(), a staff command BotContext::staff() –
 * Discord roles and the command's default permissions only hide commands,
 * they are never trusted.
 */
interface CommandHandler
{
    /** Offered (and registered with Discord) only while this is true. */
    public function enabled(): bool;

    /**
     * Discord command definition: name (lowercase), description, options,
     * name_localizations / description_localizations ("de").
     *
     * @return array<string, mixed>
     */
    public function definition(): array;

    public function handle(Interaction $interaction): InteractionResponse;
}
