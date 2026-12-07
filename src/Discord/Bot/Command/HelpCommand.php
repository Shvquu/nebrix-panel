<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot\Command;

use Nebrix\Core\Container;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\BotHandlers;
use Nebrix\Discord\Bot\CommandHandler;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionResponse;

/** /help – the commands of the bot in the user's language. */
final class HelpCommand implements CommandHandler
{
    public function __construct(private readonly BotContext $context, private readonly Container $container)
    {
    }

    public function enabled(): bool
    {
        return true;
    }

    public function definition(): array
    {
        return [
            'name' => 'help', 'type' => 1, 'dm_permission' => false,
            'description' => 'All commands of the bot',
            'name_localizations' => ['de' => 'hilfe'],
            'description_localizations' => ['de' => 'Alle Befehle des Bots'],
        ];
    }

    public function handle(Interaction $interaction): InteractionResponse
    {
        $german = $interaction->language() === 'de';
        $lines = [];
        foreach (BotHandlers::commands() as $class) {
            $handler = $this->container->get($class);
            if (!$handler instanceof CommandHandler || !$handler->enabled()) {
                continue;
            }
            $definition = $handler->definition();
            // Staff commands are hidden from members without the Discord permission (default_member_permissions).
            if (isset($definition['default_member_permissions'])
                &&($interaction->memberPermissions & (int) $definition['default_member_permissions']) === 0) {
                continue;
            }
            $name = $german ? ($definition['name_localizations']['de'] ?? $definition['name']) : $definition['name'];
            $description = $german ? ($definition['description_localizations']['de'] ?? $definition['description']) : $definition['description'];
            $lines[] = '`/' . $name . '` – ' . $description;
        }

        return InteractionResponse::embeds([[
            'title' => $this->context->t($interaction, 'Commands of the :brand bot', ['brand' => BotContext::escape($this->context->brand())]),
            'color' => $this->context->color(),
            'description' => implode("\n", $lines),
        ]]);
    }
}
