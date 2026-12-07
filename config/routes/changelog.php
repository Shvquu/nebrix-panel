<?php

declare(strict_types=1);

use Nebrix\Controller\Admin;
use Nebrix\Controller\Marketing;
use Nebrix\Http\Router;

/*
 * Changelog: the public page /changelog and Marketing → Changelog.
 */
return static function (Router $r): void {
    $r->get('/changelog', [Marketing\ChangelogController::class, 'index']);

    // Viewing needs content.view; the controller re-checks content.manage for changes.
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:content.view']], static function (Router $r): void {
        $r->get('/changelog', [Admin\ChangelogController::class, 'index']);
        $r->get('/changelog/create', [Admin\ChangelogController::class, 'create']);
        $r->post('/changelog', [Admin\ChangelogController::class, 'store']);
        $r->get('/changelog/{id:\d+}', [Admin\ChangelogController::class, 'edit']);
        $r->post('/changelog/{id:\d+}', [Admin\ChangelogController::class, 'update']);
        $r->post('/changelog/{id:\d+}/delete', [Admin\ChangelogController::class, 'delete']);
    });
};
