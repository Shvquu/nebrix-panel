<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Application shell of the panels (redesign phase 3): skip link, grouped
 * sidebar with aria-current, the collapsed rail rendered from the nx_sidebar
 * cookie, the theme and profile menus, the "Order" menu, the cart badge and
 * the shared partials of the administration.
 */
final class ShellMarkupTest extends FeatureTestCase
{
    public function testCustomerShellRendersTheGroupedNavigationAndMenus(): void
    {
        $this->actingAs($this->createUser());
        $page = $this->get('/services')->body();

        self::assertStringStartsWith('<!doctype html>', $page);
        self::assertMatchesRegularExpression('#<body[^>]*>\s*<a class="ui-skip" href="\#main">#', $page, 'The skip link is the first element of the body.');
        self::assertStringContainsString('<main class="ui-content p-content" id="main" tabindex="-1">', $page);
        self::assertStringContainsString('<aside class="ui-sidebar" id="portal-sidebar" data-sidebar aria-label="Main navigation">', $page);
        self::assertStringContainsString('<nav class="ui-nav p-nav" aria-label="Menu">', $page, 'palette.js collects the pages from .p-nav');
        foreach (['overview' => 'Overview', 'products' => 'Products', 'finances' => 'Finances', 'support' => 'Support', 'account' => 'Account'] as $key => $label) {
            self::assertStringContainsString('<div class="ui-nav__label" id="nav-' . $key . '">' . $label . '</div>', $page);
        }
        self::assertStringNotContainsString('id="nav-order"', $page, 'The store groups live in the top bar menu, not in the sidebar.');
        self::assertMatchesRegularExpression('#<a class="ui-nav__link is-active" href="/services" aria-current="page" data-tooltip="My services">#', $page);
        self::assertStringContainsString('<a class="ui-nav__link" href="/wallet" data-tooltip="Wallet">', $page);
        self::assertStringContainsString('href="/account/settings"', $page);
        self::assertStringContainsString('href="/cancel-contract"', $page);
        self::assertStringContainsString('href="/withdraw-contract"', $page);
        self::assertStringContainsString('<button type="button" class="ui-sidebar__collapse" data-sidebar-collapse aria-controls="portal-sidebar" aria-expanded="true"', $page);
        self::assertStringContainsString('<div class="ui-backdrop" data-sheet-backdrop hidden></div>', $page);

        // Top bar: menu button, search contract, order menu with the store groups, cart, bell, theme and profile menus.
        self::assertStringContainsString('data-sidebar-toggle aria-label="Menu" aria-controls="portal-sidebar"', $page);
        self::assertStringContainsString('<form class="ui-search" method="get" action="/store" role="search" data-palette-trigger>', $page);
        self::assertStringContainsString('id="ui-order-menu" role="menu" aria-label="Order now" data-palette-pages="" hidden', $page);
        self::assertStringContainsString('role="menuitem" tabindex="-1" href="/store?group=server"', $page);
        self::assertStringContainsString('href="/store">', $page);
        self::assertStringContainsString('<a class="ui-iconbtn" href="/cart" aria-label="Cart"', $page);
        self::assertStringNotContainsString('ui-iconbtn__count', $page, 'No badge for an empty cart.');
        self::assertStringContainsString('data-bell-badge', $page);
        self::assertStringContainsString('aria-haspopup="menu" aria-expanded="false" aria-controls="ui-theme-menu" data-menu-toggle', $page);
        foreach (['light' => 'false', 'dark' => 'false', 'system' => 'true'] as $theme => $checked) {
            self::assertStringContainsString('role="menuitemradio" tabindex="-1" aria-checked="' . $checked . '" data-theme-set="' . $theme . '"', $page);
        }
        self::assertStringContainsString('aria-controls="ui-profile-menu"', $page);
        self::assertStringContainsString('role="menuitem" tabindex="-1" href="/account/profile"', $page);
        self::assertStringNotContainsString('href="/admin"', $page, 'Customers get no administration entry.');
        self::assertMatchesRegularExpression('#<form method="post" action="/logout">.*?<button type="submit" class="ui-menu__item ui-menu__item--danger" role="menuitem" tabindex="-1">#s', $page);
        self::assertStringContainsString('<script src="/assets/js/ui/boot.js?v=', $page);
        self::assertDoesNotMatchRegularExpression('#<script src="/assets/js/ui/boot.js[^>]*defer#', $page, 'The boot script runs before the first paint.');
        self::assertStringContainsString('<template data-icon="bell">', $page);
        self::assertStringNotContainsString('data-cp-icon=', $page, 'One set of icon templates per page.');
        self::assertMatchesRegularExpression('#<noscript><form method="post" action="/logout"><input type="hidden" name="_token"[^>]*><button type="submit"#', $page, 'Signing out stays reachable without JavaScript.');
    }

    public function testSidebarStateAndThemeComeFromTheCookies(): void
    {
        $this->actingAs($this->createUser());
        $page = $this->get('/dashboard')->body();
        self::assertMatchesRegularExpression('#<html lang="[a-z]+" data-theme="system">#', $page);

        $this->cookies['nx_sidebar'] = 'collapsed';
        $this->cookies['nx_theme'] = 'dark';
        $page = $this->get('/dashboard')->body();
        self::assertMatchesRegularExpression('#<html lang="[a-z]+" data-theme="dark" data-sidebar="collapsed">#', $page, 'Rendered by the server, so there is no flash.');
        self::assertStringContainsString('data-sidebar-collapse aria-controls="portal-sidebar" aria-expanded="false"', $page);
        self::assertStringContainsString('aria-checked="true" data-theme-set="dark"', $page);

        $this->cookies['nx_sidebar'] = 'something-else';
        self::assertStringNotContainsString('data-sidebar="', $this->get('/dashboard')->body());
    }

    public function testConditionalEntriesAndTheCartBadge(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('system.tickets_enabled', false);
        $settings->set('referral.enabled', false);
        $customer = $this->createUser();
        $this->actingAs($customer);
        $page = $this->get('/dashboard')->body();
        self::assertStringNotContainsString('href="/tickets" ', $page);
        self::assertStringNotContainsString('href="/account/referrals"', $page);
        self::assertStringNotContainsString('href="/account/partner"', $page);

        $now = $this->clock()->nowString();
        $product = $this->db->insert('nx_products', ['category' => 'vps', 'name' => 'Cart VPS', 'slug' => 'cart-vps', 'description' => '', 'features' => '', 'price' => 500, 'setup_fee' => 0, 'currency' => 'EUR', 'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'provisioning_config' => '{}', 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $cart = $this->db->insert('nx_carts', ['user_id' => $customer->id, 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('nx_cart_items', ['cart_id' => $cart, 'product_id' => $product, 'billing_cycle' => 'monthly', 'options' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('nx_cart_items', ['cart_id' => $cart, 'product_id' => $product, 'billing_cycle' => 'monthly', 'options' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        $page = $this->get('/dashboard')->body();
        self::assertStringContainsString('aria-label="Cart (2 items)"', $page);
        self::assertStringContainsString('<span class="ui-iconbtn__count" aria-hidden="true">2</span>', $page);
    }

    public function testStaffGetTheAdministrationInTheProfileMenuAndTheAdminUsesTheSharedShell(): void
    {
        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        $page = $this->get('/dashboard')->body();
        self::assertStringContainsString('role="menuitem" tabindex="-1" href="/admin"', $page);

        $admin = $this->get('/admin/customers')->body();
        self::assertStringContainsString('<a class="ui-skip" href="#main">', $admin);
        self::assertStringContainsString('<aside class="ui-sidebar" id="portal-sidebar" data-sidebar aria-label="Main navigation">', $admin);
        self::assertStringContainsString('<span class="ui-sidebar__badge">Admin</span>', $admin);
        self::assertMatchesRegularExpression('#<a class="ui-nav__link is-active" href="/admin/customers" aria-current="page"#', $admin);
        self::assertStringNotContainsString('<a class="ui-nav__link is-active" href="/admin" ', $admin, 'The dashboard entry matches exactly.');
        self::assertStringContainsString('action="/admin/customers" role="search" data-palette-trigger', $admin);
        self::assertStringContainsString('data-topbar-optional href="/status"', $admin);
        self::assertStringContainsString('role="menuitem" tabindex="-1" href="/account/security"', $admin);
        self::assertStringContainsString('role="menuitem" tabindex="-1" href="/dashboard"', $admin);
        self::assertStringNotContainsString('ui-order-menu', $admin, 'No store menu in the administration.');
        self::assertStringNotContainsString('href="/cart"', $admin);
        self::assertStringNotContainsString('data-bottom-nav', $admin);
        self::assertStringContainsString('href="/account/security">My security</a>', $admin);
    }

    public function testStylesheetsOfPagesAreLinkedInTheHead(): void
    {
        $this->actingAs($this->createUser());
        foreach (['/dashboard' => 'dashboard.css', '/services' => 'dashboard.css', '/invoices' => 'finance.css', '/tickets/create' => 'support.css'] as $path => $sheet) {
            $page = $this->get($path)->body();
            $head = substr($page, 0, (int) strpos($page, '</head>'));
            self::assertStringContainsString('css/' . $sheet, $head, $path);
            self::assertStringNotContainsString('css/' . $sheet, substr($page, strlen($head)), $path . ': not linked inside the body');
        }
    }
}
