<?php

declare(strict_types=1);

use Nebrix\Controller\MediaVariantController;
use Nebrix\Http\Router;

/*
 * Performance: responsive image variants (AVIF/WebP, content-hashed names).
 */
return static function (Router $r): void {
    $r->get('/media/v/{name:[a-f0-9]{32}\.\d{2,4}\.[a-f0-9]{10}\.(?:avif|webp)}', [MediaVariantController::class, 'marketing']);
    $r->get('/media/games/v/{name:[a-f0-9]{32}\.\d{2,4}\.[a-f0-9]{10}\.(?:avif|webp)}', [MediaVariantController::class, 'game']);
};
