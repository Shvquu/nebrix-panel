<?php

declare(strict_types=1);

use Nebrix\Controller\Admin\ServiceLiveController;
use Nebrix\Controller\Customer\LiveController;
use Nebrix\Http\Router;

/*
 * Live status and game server comfort (see DOCUMENTATION/LIVE_AND_GAMES.md):
 * status stream (server-sent events) and its polling fallback for customers
 * and for the admin service page.
 */
return static function (Router $r): void {
    $r->group(['middleware' => ['auth', 'verified']], static function (Router $r): void {
        $r->get('/live/stream', [LiveController::class, 'stream']);
        $r->get('/live/status', [LiveController::class, 'status']);
    });

    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:services.view']], static function (Router $r): void {
        $r->get('/services/{id:\d+}/live/stream', [ServiceLiveController::class, 'stream']);
        $r->get('/services/{id:\d+}/live/status', [ServiceLiveController::class, 'status']);
    });
};
