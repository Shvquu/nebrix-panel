<?php

declare(strict_types=1);

use Nebrix\Controller\Admin\GameServerController as AdminGameServerController;
use Nebrix\Controller\Admin\ServiceLiveController;
use Nebrix\Controller\Customer\GameServerController;
use Nebrix\Controller\Customer\LiveController;
use Nebrix\Http\Router;

/*
 * Live status and game server comfort (see DOCUMENTATION/LIVE_AND_GAMES.md):
 * status stream (server-sent events) and its polling fallback for customers
 * and for the admin service page, game server console.
 */
return static function (Router $r): void {
    $r->group(['middleware' => ['auth', 'verified']], static function (Router $r): void {
        $r->get('/live/stream', [LiveController::class, 'stream']);
        $r->get('/live/status', [LiveController::class, 'status']);

        // Own and shared services; the controller checks view/manage per service.
        $r->get('/services/{id:\d+}/game-console', [GameServerController::class, 'console']);
        $r->post('/services/{id:\d+}/game-console/session', [GameServerController::class, 'consoleSession']);
        $r->get('/services/{id:\d+}/play-status', [GameServerController::class, 'playStatus']);
    });

    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:services.view']], static function (Router $r): void {
        $r->get('/services/{id:\d+}/live/stream', [ServiceLiveController::class, 'stream']);
        $r->get('/services/{id:\d+}/live/status', [ServiceLiveController::class, 'status']);
    });
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:services.manage']], static function (Router $r): void {
        $r->get('/services/{id:\d+}/game-console', [AdminGameServerController::class, 'console']);
        $r->post('/services/{id:\d+}/game-console/session', [AdminGameServerController::class, 'consoleSession']);
    });
};
