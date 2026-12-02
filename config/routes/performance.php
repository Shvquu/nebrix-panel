<?php

declare(strict_types=1);

use Nebrix\Controller\Admin;
use Nebrix\Controller\MediaVariantController;
use Nebrix\Controller\WebVitalsController;
use Nebrix\Http\Router;

/*
 * Performance: responsive image variants (AVIF/WebP, content-hashed names),
 * Web Vitals beacons of real visitors and Admin → Performance.
 */
return static function (Router $r): void {
    $r->get('/media/v/{name:[a-f0-9]{32}\.[1-9]\d{0,3}\.[a-f0-9]{10}\.(?:avif|webp)}', [MediaVariantController::class, 'marketing']);
    $r->get('/media/games/v/{name:[a-f0-9]{32}\.[1-9]\d{0,3}\.[a-f0-9]{10}\.(?:avif|webp)}', [MediaVariantController::class, 'game']);

    // sendBeacon cannot send a CSRF token; the controller checks the origin, rate-limits and stores only aggregates.
    $r->post('/rum', [WebVitalsController::class, 'store'], ['csrf' => false]);

    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:settings.system']], static function (Router $r): void {
        $r->get('/performance', [Admin\PerformanceController::class, 'index']);
        $r->post('/performance/cache/clear', [Admin\PerformanceController::class, 'clearCache']);
    });
};
