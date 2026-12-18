<?php

declare(strict_types=1);

use Nebrix\Controller\Admin\LegalTextController;
use Nebrix\Controller\LegalController;
use Nebrix\Http\Router;

/*
 * Legal pages (imprint, privacy policy, terms) and their texts under
 * Admin → Configuration → Legal texts (Nebrix\Website\LegalPages).
 */
return static function (Router $r): void {
    $r->get('/impressum', [LegalController::class, 'imprint']);
    $r->get('/datenschutz', [LegalController::class, 'privacy']);
    $r->get('/agb', [LegalController::class, 'terms']);

    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:settings.general']], static function (Router $r): void {
        $r->get('/legal', [LegalTextController::class, 'index']);
        $r->post('/legal/{kind:imprint|privacy|terms}', [LegalTextController::class, 'update']);
    });
};
