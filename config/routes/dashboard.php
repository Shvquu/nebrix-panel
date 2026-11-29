<?php

declare(strict_types=1);

use Nebrix\Controller\Customer\DashboardController;
use Nebrix\Controller\Customer\ServiceCardController;
use Nebrix\Http\Router;

/*
 * Customer dashboard area: data of the service cards (mini graphs, labels).
 * Every lookup goes through TeamService (own services or shared ones).
 */
return static function (Router $r): void {
    $r->group(['middleware' => ['auth', 'verified']], static function (Router $r): void {
        $r->get('/services/{id:\d+}/sparkline.json', [ServiceCardController::class, 'sparkline']);
        $r->post('/services/{id:\d+}/labels', [ServiceCardController::class, 'labels']);

        // Order and visibility of the dashboard widgets (per user).
        $r->post('/dashboard/layout', [DashboardController::class, 'saveLayout']);
        $r->post('/dashboard/layout/reset', [DashboardController::class, 'resetLayout']);
        $r->post('/dashboard/onboarding/dismiss', [DashboardController::class, 'dismissOnboarding']);
    });
};
