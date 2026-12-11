<?php

declare(strict_types=1);

use Nebrix\Controller\Admin;
use Nebrix\Controller\CommunityController;
use Nebrix\Http\Router;

/*
 * WhatsApp community or channel: the public join page and the prepared
 * posts in Marketing → WhatsApp posts.
 */
return static function (Router $r): void {
    // Join page (only while a link is set).
    $r->get('/whatsapp', [CommunityController::class, 'whatsapp']);

    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:whatsapp.post']], static function (Router $r): void {
        $r->get('/whatsapp', [Admin\WhatsAppPostController::class, 'index']);
        $r->post('/whatsapp/{id:\d+}/posted', [Admin\WhatsAppPostController::class, 'posted']);
        $r->post('/whatsapp/{id:\d+}/skip', [Admin\WhatsAppPostController::class, 'skip']);
    });
};
