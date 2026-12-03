<?php

declare(strict_types=1);

use Nebrix\Controller\Customer\SettingsController;
use Nebrix\Controller\Shell\NotificationController;
use Nebrix\Controller\Shell\SearchController;
use Nebrix\Controller\Customer\WalletController;
use Nebrix\Controller\Shell\TransactionController;
use Nebrix\Http\Router;

/*
 * Interface frame of the customer and admin areas: command palette search,
 * notification center (bell), the customer's transaction list and wallet of the menu,
 * the account settings page (language, theme, auto-pay).
 */
return static function (Router $r): void {
    // Customer area
    $r->group(['middleware' => ['auth', 'verified']], static function (Router $r): void {
        $r->get('/search', [SearchController::class, 'customer']);
        // Payments and refunds of the account (menu entry "Transactions").
        $r->get('/transactions', [TransactionController::class, 'index']);
        // Wallet: credit balance, ledger, top-up and the auto-pay-from-credit switch.
        $r->get('/wallet', [WalletController::class, 'show']);
        $r->post('/wallet/auto-pay', [WalletController::class, 'autoPay']);

        $r->get('/notifications', [NotificationController::class, 'customerIndex']);
        $r->get('/notifications/feed', [NotificationController::class, 'customerFeed']);
        $r->post('/notifications/read-all', [NotificationController::class, 'customerReadAll']);
        $r->post('/notifications/{id:\d+}/read', [NotificationController::class, 'customerRead']);
        $r->post('/notifications/{id:\d+}/open', [NotificationController::class, 'customerOpen']);

        // Account › Settings (redesign phase 5.8): language, theme cookie, auto-pay from credit.
        $r->get('/account/settings', [SettingsController::class, 'show']);
        $r->post('/account/settings', [SettingsController::class, 'update']);
    });

    // Administration (search groups are filtered by the staff member's permissions;
    // notifications are the staff member's own)
    $r->group(['prefix' => '/admin', 'middleware' => ['auth', 'staff']], static function (Router $r): void {
        $r->get('/search', [SearchController::class, 'admin']);

        $r->get('/notifications', [NotificationController::class, 'adminIndex']);
        $r->get('/notifications/feed', [NotificationController::class, 'adminFeed']);
        $r->post('/notifications/read-all', [NotificationController::class, 'adminReadAll']);
        $r->post('/notifications/{id:\d+}/read', [NotificationController::class, 'adminRead']);
        $r->post('/notifications/{id:\d+}/open', [NotificationController::class, 'adminOpen']);
    });
};
