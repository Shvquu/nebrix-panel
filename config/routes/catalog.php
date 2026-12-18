<?php

declare(strict_types=1);

use Nebrix\Controller\Admin;
use Nebrix\Http\Router;

/*
 * Deleting and archiving catalog entries (Admin → Products, Admin → Games):
 * confirmation pages first (no JavaScript needed), then the action.
 * Viewing the administration needs products.view; every page and action
 * here re-checks products.manage in the controller. POST routes are
 * CSRF-protected by the global middleware.
 */
return static function (Router $r): void {
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:products.view']], static function (Router $r): void {
        // Bulk deletion from the product list (at most ProductRemoval::MAX_BULK products per request).
        $r->get('/products/bulk', [Admin\ProductRemovalController::class, 'bulkConfirm']);
        $r->post('/products/bulk/delete', [Admin\ProductRemovalController::class, 'bulkRemove']);
        $r->get('/products/bulk/result', [Admin\ProductRemovalController::class, 'bulkResult']);
        $r->get('/products/{id:\d+}/delete', [Admin\ProductRemovalController::class, 'confirm']);
        $r->post('/products/{id:\d+}/delete', [Admin\ProductRemovalController::class, 'remove']);
        $r->post('/products/{id:\d+}/restore', [Admin\ProductRemovalController::class, 'restore']);
        // Deleting a game: confirmation page (the deletion itself is POST /admin/games/{id}/delete in games.php).
        $r->get('/games/{id:\d+}/delete', [Admin\GameController::class, 'confirmDelete']);
        // Locations (data centres) and the locations of a product; changes need products.manage (checked in the controller).
        $r->get('/locations', [Admin\LocationController::class, 'index']);
        $r->post('/locations', [Admin\LocationController::class, 'store']);
        $r->get('/locations/{id:\d+}', [Admin\LocationController::class, 'edit']);
        $r->post('/locations/{id:\d+}', [Admin\LocationController::class, 'update']);
        $r->post('/locations/{id:\d+}/delete', [Admin\LocationController::class, 'delete']);
        // Game server locations from Pterodactyl: switch and "Synchronise now"; per product back to automatic.
        $r->post('/locations/pterodactyl', [Admin\LocationController::class, 'pterodactyl']);
        $r->post('/products/{id:\d+}/locations/automatic', [Admin\LocationController::class, 'automatic']);
        $r->get('/products/{id:\d+}/locations', [Admin\LocationController::class, 'product']);
        $r->post('/products/{id:\d+}/locations', [Admin\LocationController::class, 'saveProduct']);
    });
};
