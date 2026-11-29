<?php

declare(strict_types=1);

use Nebrix\Controller\Customer\BulkController;
use Nebrix\Controller\Customer\DashboardController;
use Nebrix\Controller\Customer\ServiceCardController;
use Nebrix\Http\Router;

/*
 * Customer dashboard area: data of the service cards (mini graphs, labels),
 * bulk actions, dashboard layout and onboarding checklist.
 * Every lookup goes through TeamService (own services or shared ones).
 */
return static function (Router $r): void {
    $r->group(['middleware' => ['auth', 'verified']], static function (Router $r): void {
        $r->get('/services/{id:\d+}/sparkline.json', [ServiceCardController::class, 'sparkline']);
        $r->post('/services/{id:\d+}/labels', [ServiceCardController::class, 'labels']);

        // Bulk actions: start/stop/restart services, pay invoices with account credit.
        $r->post('/services/bulk', [BulkController::class, 'services']);
        $r->post('/invoices/bulk-pay', [BulkController::class, 'invoices']);

        // Order and visibility of the dashboard widgets (per user).
        $r->post('/dashboard/layout', [DashboardController::class, 'saveLayout']);
        $r->post('/dashboard/layout/reset', [DashboardController::class, 'resetLayout']);
        $r->post('/dashboard/onboarding/dismiss', [DashboardController::class, 'dismissOnboarding']);
    });
};
