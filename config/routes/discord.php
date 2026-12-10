<?php

declare(strict_types=1);

use Nebrix\Controller\Admin;
use Nebrix\Controller\Discord\InteractionController;
use Nebrix\Http\Router;

/*
 * Discord bot: the interactions endpoint (slash commands, buttons, forms)
 * and Admin → Discord. Features add their admin routes inside the group.
 */
return static function (Router $r): void {
    // Authenticated by the Ed25519 signature of every request, therefore no CSRF token.
    $r->post('/discord/interactions', [InteractionController::class, 'handle'], ['csrf' => false]);

    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:discord.manage']], static function (Router $r): void {
        $r->get('/discord', [Admin\DiscordBotController::class, 'index']);
        $r->post('/discord/commands', [Admin\DiscordBotController::class, 'registerCommands']);
        $r->post('/discord/token-check', [Admin\DiscordBotController::class, 'checkToken']);
        $r->get('/discord/tickets', [Admin\DiscordTicketController::class, 'index']);
        $r->post('/discord/tickets/panel', [Admin\DiscordTicketController::class, 'publish']);
        $r->post('/discord/tickets/panel/remove', [Admin\DiscordTicketController::class, 'remove']);

        // Giveaways and role panels (DOCUMENTATION/DISCORD.md).
        $r->get('/discord/giveaways', [Admin\DiscordGiveawayController::class, 'index']);
        $r->get('/discord/giveaways/create', [Admin\DiscordGiveawayController::class, 'create']);
        $r->post('/discord/giveaways', [Admin\DiscordGiveawayController::class, 'store']);
        $r->get('/discord/giveaways/{id:\d+}', [Admin\DiscordGiveawayController::class, 'show']);
        $r->post('/discord/giveaways/{id:\d+}', [Admin\DiscordGiveawayController::class, 'update']);
        $r->post('/discord/giveaways/{id:\d+}/end', [Admin\DiscordGiveawayController::class, 'end']);
        $r->post('/discord/giveaways/{id:\d+}/cancel', [Admin\DiscordGiveawayController::class, 'cancel']);
        $r->post('/discord/giveaways/{id:\d+}/reroll', [Admin\DiscordGiveawayController::class, 'reroll']);
        $r->get('/discord/role-panels', [Admin\DiscordRolePanelController::class, 'index']);
        $r->get('/discord/role-panels/create', [Admin\DiscordRolePanelController::class, 'create']);
        $r->post('/discord/role-panels', [Admin\DiscordRolePanelController::class, 'store']);
        $r->get('/discord/role-panels/{id:\d+}', [Admin\DiscordRolePanelController::class, 'show']);
        $r->post('/discord/role-panels/{id:\d+}', [Admin\DiscordRolePanelController::class, 'update']);
        $r->post('/discord/role-panels/{id:\d+}/publish', [Admin\DiscordRolePanelController::class, 'publish']);
        $r->post('/discord/role-panels/{id:\d+}/delete', [Admin\DiscordRolePanelController::class, 'delete']);
    });
};
