<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * App-like navigation: prefetch switch, view transition markup, flash
 * messages as toasts (with a server-rendered fallback) and the CSP keyword
 * for speculation rules.
 */
final class NavigationTest extends FeatureTestCase
{
    public function testFlashMessagesAreRenderedAsToastsInThePanels(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);
        $response = $this->post('/account/notifications', ['email' => ['payment_received']]);
        $page = $this->followRedirect($response)->body();

        self::assertStringContainsString('class="nx-toasts" data-toasts', $page);
        self::assertMatchesRegularExpression('#<div class="nx-toast nx-toast-success" role="status" data-toast="success">#', $page);
        self::assertStringContainsString('Your notification settings have been saved.', $page);
        self::assertStringNotContainsString('flash-stack', $page, 'The page-top flash box is replaced in the panels.');
        self::assertStringContainsString('js/shell/navigation.js', $page);

        // Errors are alerts (no automatic hiding, see shell.css).
        $this->post('/account/ssh-keys', ['name' => 'x', 'public_key' => 'not a key']);
        $page = $this->get('/account/ssh-keys')->body();
        self::assertMatchesRegularExpression('#nx-toast-error" role="alert"#', $page);
    }

    public function testSignInPagesKeepTheClassicFlashBox(): void
    {
        $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password-123']);
        $page = $this->get('/login')->body();
        self::assertStringNotContainsString('nx-toasts', $page);
        self::assertStringNotContainsString('js/shell/navigation.js', $page);
    }

    public function testPrefetchCanBeSwitchedOff(): void
    {
        $this->actingAs($this->createUser());
        self::assertStringContainsString('data-shell data-prefetch="on"', $this->get('/dashboard')->body());

        $this->app->container()->get(SettingsRepository::class)->set('shell.prefetch', false);
        self::assertStringContainsString('data-shell data-prefetch="off"', $this->get('/dashboard')->body());

        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        self::assertStringContainsString('data-shell data-prefetch="off"', $this->get('/admin')->body());
    }

    public function testCspAllowsOnlySpeculationRulesInline(): void
    {
        $this->actingAs($this->createUser());
        $csp = (string) $this->get('/dashboard')->header('Content-Security-Policy');
        self::assertMatchesRegularExpression("#script-src 'self'[^;]* 'inline-speculation-rules'#", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
        self::assertStringNotContainsString('unsafe-eval', $csp);
        // Pages with their own additions keep the keyword at the end of script-src.
        self::assertStringContainsString("'inline-speculation-rules'", \Nebrix\Http\SecurityHeaders::contentSecurityPolicy(['script-src' => ['https://challenges.cloudflare.com']]));
    }

    public function testLayoutsCarryNoInlineScriptsOrStyles(): void
    {
        $this->actingAs($this->createUser());
        foreach (['/dashboard', '/account/profile'] as $path) {
            $page = $this->get($path)->body();
            self::assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#', $page, $path . ': no inline script');
            self::assertDoesNotMatchRegularExpression('#\sstyle="#', $page, $path . ': no inline style');
            self::assertDoesNotMatchRegularExpression('#\son[a-z]+="#', $page, $path . ': no inline handler');
        }
    }
}
