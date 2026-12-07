<?php

declare(strict_types=1);

use Nebrix\Controller\Admin;
use Nebrix\Http\Router;

/*
 * Admin → Discord → Announcements (DOCUMENTATION/DISCORD.md). The
 * controller re-checks discord.manage.
 */
return static function (Router $r): void {
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:discord.manage']], static function (Router $r): void {
        $r->get('/discord/announcements', [Admin\DiscordAnnouncementController::class, 'index']);
        $r->post('/discord/announcements', [Admin\DiscordAnnouncementController::class, 'store']);
        $r->get('/discord/announcements/{id:\d+}', [Admin\DiscordAnnouncementController::class, 'edit']);
        $r->post('/discord/announcements/{id:\d+}', [Admin\DiscordAnnouncementController::class, 'update']);
        $r->post('/discord/announcements/{id:\d+}/delete', [Admin\DiscordAnnouncementController::class, 'delete']);
    });
};
