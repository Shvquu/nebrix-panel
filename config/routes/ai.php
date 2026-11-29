<?php

declare(strict_types=1);

use Nebrix\Controller\Admin\AiTextController;
use Nebrix\Http\Router;

/*
 * AI texts for staff (OpenAI): the AI text studio and the JSON endpoints used
 * by the studio and the "Create with AI" buttons of the content forms. Every
 * route needs the permission ai.use; the POST routes are CSRF-protected.
 */
return static function (Router $r): void {
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:ai.use']], static function (Router $r): void {
        $r->get('/ai', [AiTextController::class, 'studio']);
        $r->post('/ai/generate', [AiTextController::class, 'generate']);
        $r->post('/ai/preview', [AiTextController::class, 'preview']);
    });
};
