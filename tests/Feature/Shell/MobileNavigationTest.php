<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Bottom navigation of the customer area on small screens: the four main
 * areas plus "Menu", which opens the existing side menu (with a no-JS
 * anchor fallback).
 */
final class MobileNavigationTest extends FeatureTestCase
{
    public function testCustomerPagesRenderTheBottomNavigation(): void
    {
        $this->actingAs($this->createUser());
        $page = $this->get('/invoices')->body();

        self::assertStringContainsString('<nav class="nx-bottom-nav" aria-label="Quick navigation" data-bottom-nav>', $page);
        foreach (['/dashboard', '/services', '/invoices', '/tickets'] as $href) {
            self::assertStringContainsString('href="' . $href . '" class="nx-bottom-link', $page);
        }
        self::assertMatchesRegularExpression('#href="/invoices" class="nx-bottom-link is-active" aria-current="page"#', $page);
        // "Menu" works without JavaScript too: an anchor to the side menu (shown with :target).
        self::assertStringContainsString('href="#portal-sidebar" class="nx-bottom-link" data-sheet-toggle aria-controls="portal-sidebar"', $page);
        self::assertStringContainsString('id="portal-sidebar"', $page);
        self::assertStringContainsString('js/shell/mobile.js', $page);
        self::assertStringContainsString('viewport-fit=cover', $page, 'Safe-area insets need viewport-fit=cover.');
    }

    public function testSupportLeadsToTheHelpCenterWhenTicketsAreOff(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('system.tickets_enabled', false);
        $this->actingAs($this->createUser());
        $page = $this->get('/dashboard')->body();
        self::assertStringNotContainsString('href="/tickets" class="nx-bottom-link', $page);
        self::assertStringContainsString('href="/help" class="nx-bottom-link', $page);
    }

    public function testTheAdministrationHasNoBottomNavigation(): void
    {
        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        self::assertStringNotContainsString('data-bottom-nav', $this->get('/admin')->body());
        $this->cookies = [];
        self::assertStringNotContainsString('data-bottom-nav', $this->get('/login')->body());
    }
}
