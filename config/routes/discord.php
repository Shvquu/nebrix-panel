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
        $r->get('/discord/tickets', [Admin\DiscordTicketController::class, 'index']);
        $r->post('/discord/tickets/panel', [Admin\DiscordTicketController::class, 'publish']);
        $r->post('/discord/tickets/panel/remove', [Admin\DiscordTicketController::class, 'remove']);
    });
};
