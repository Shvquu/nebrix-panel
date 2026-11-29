<?php

declare(strict_types=1);

use Nebrix\Controller\Shell\SearchController;
use Nebrix\Http\Router;

/*
 * Interface frame of the customer and admin areas: command palette search.
 */
return static function (Router $r): void {
    // Customer area
    $r->group(['middleware' => ['auth', 'verified']], static function (Router $r): void {
        $r->get('/search', [SearchController::class, 'customer']);
    });

    // Administration (groups are filtered by the staff member's permissions)
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff']], static function (Router $r): void {
        $r->get('/search', [SearchController::class, 'admin']);
    });
};
