<?php

declare(strict_types=1);

use Nebrix\Controller\Admin;
use Nebrix\Controller\Customer;
use Nebrix\Controller\GameImageController;
use Nebrix\Controller\WebsiteController;
use Nebrix\Http\Router;

/*
 * Game catalog: page of a game on the website (the game picker itself is
 * /products/gameserver), cover images, administration (Catalog → Games),
 * server software of a game and "Change software" of a game server.
 */
return static function (Router $r): void {
    $r->get('/products/gameserver/{game:[a-z0-9]+(?:-[a-z0-9]+)*}', [WebsiteController::class, 'game']);
    $r->get('/media/games/{name:[a-f0-9]{32}\.(?:png|jpg)}', [GameImageController::class, 'show']);

    // Viewing needs products.view; the controller re-checks products.manage for changes.
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:products.view']], static function (Router $r): void {
        $r->get('/games', [Admin\GameController::class, 'index']);
        $r->get('/games/create', [Admin\GameController::class, 'create']);
        $r->post('/games', [Admin\GameController::class, 'store']);
        $r->get('/games/{id:\d+}', [Admin\GameController::class, 'edit']);
        $r->post('/games/{id:\d+}', [Admin\GameController::class, 'update']);
        $r->post('/games/{id:\d+}/delete', [Admin\GameController::class, 'delete']);
        // Game catalog preset (import with preview): products.manage, re-checked by the controller.
        $r->get('/games/preset', [Admin\GamePresetController::class, 'show']);
        $r->post('/games/preset/preview', [Admin\GamePresetController::class, 'preview']);
        $r->post('/games/preset/import', [Admin\GamePresetController::class, 'import']);
        // Server software (Pterodactyl eggs): products.manage, re-checked by the controller.
        $r->post('/games/{id:\d+}/variants', [Admin\GameVariantController::class, 'save']);
        $r->post('/games/{id:\d+}/variants/sync', [Admin\GameVariantController::class, 'sync']);
    });

    // "Change software" of a game server: own and shared services (the controller checks the manage permission).
    $r->group(['middleware' => ['auth', 'verified']], static function (Router $r): void {
        $r->get('/services/{id:\d+}/software', [Customer\GameSoftwareController::class, 'show']);
        $r->post('/services/{id:\d+}/software', [Customer\GameSoftwareController::class, 'change']);
    });
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff', 'permission:services.manage']], static function (Router $r): void {
        $r->get('/services/{id:\d+}/software', [Admin\GameSoftwareController::class, 'show']);
        $r->post('/services/{id:\d+}/software', [Admin\GameSoftwareController::class, 'change']);
    });
};
