<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

/**
 * Registry of the bot features (like the job registry): commands,
 * components (buttons, select menus, forms), gateway event handlers and
 * presence providers. Each feature adds its classes here.
 */
final class BotHandlers
{
    /**
     * @return list<class-string<CommandHandler>>
     */
    public static function commands(): array
    {
        return [
            Command\HelpCommand::class,
            Command\LinkCommand::class,
            Command\AccountCommand::class,
            Command\ServicesCommand::class,
            Command\InvoicesCommand::class,
            \Nebrix\Discord\Giveaways\GiveawayCommand::class,
            \Nebrix\Discord\Announce\StatusCommand::class,
            \Nebrix\Discord\Announce\ChangelogCommand::class,
        ];
    }

    /**
     * @return list<class-string<ComponentHandler>>
     */
    public static function components(): array
    {
        return [
            \Nebrix\Discord\Tickets\TicketComponent::class,
            \Nebrix\Discord\Giveaways\GiveawayButtons::class,
            \Nebrix\Discord\Roles\RolePanelComponents::class,
        ];
    }

    /**
     * @return list<class-string<GatewayEventHandler>>
     */
    public static function gateway(): array
    {
        return [
            \Nebrix\Discord\Tickets\TicketThreadMessages::class,
            \Nebrix\Discord\Roles\RoleReactionHandler::class,
        ];
    }

    /**
     * @return list<class-string<PresenceProvider>>
     */
    public static function presence(): array
    {
        return [
            \Nebrix\Discord\Announce\StatusPresence::class,
        ];
    }
}
