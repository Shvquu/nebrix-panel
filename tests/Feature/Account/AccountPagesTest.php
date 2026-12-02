<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Account;

use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Redesigned account pages (phase 5.8): shared sub-navigation with the current
 * page marked, the device summaries of the security page, no inline styles,
 * every page still behind the sign-in.
 */
final class AccountPagesTest extends FeatureTestCase
{
    private const PAGES = ['/account/profile', '/account/settings', '/account/security', '/account/team', '/account/notifications', '/account/communication', '/account/ssh-keys', '/account/api-tokens', '/account/referrals', '/account/partner', '/notifications'];

    public function testEveryAccountPageRendersTheSubNavigationWithTheCurrentEntry(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        foreach (['referral.enabled', 'partner.enabled', 'newsletter.enabled', 'api.enabled', 'api.customer_tokens'] as $key) {
            $settings->set($key, true);
        }
        foreach (self::PAGES as $path) {
            self::assertTrue($this->get($path)->isRedirect(), $path . ' needs a sign-in');
        }

        $this->actingAs($this->createUser());
        foreach (self::PAGES as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response->status(), $path);
            $page = $response->body();
            self::assertStringContainsString('<nav class="ui-tabs ui-tabs--scroll acct-nav" aria-label="Account">', $page, $path);
            self::assertStringContainsString('href="' . $path . '" class="is-active" aria-current="page"', $page, $path . ': current entry');
            self::assertSame(1, substr_count($page, 'class="is-active" aria-current="page"'), $path . ': exactly one current entry in the sub-navigation');
            self::assertStringContainsString('<nav class="ui-crumbs"', $page, $path . ': breadcrumbs');
            self::assertDoesNotMatchRegularExpression('#\sstyle="#', $page, $path . ': no inline styles');
            self::assertDoesNotMatchRegularExpression('#<script(?![^>]*\ssrc=)#', $page, $path . ': no inline scripts');
        }
    }

    public function testSecurityPageSummarisesDevicesAndKeepsTheRawAgentInATitle(): void
    {
        $user = $this->createUser();
        $now = $this->clock()->nowString();
        $phone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
        $this->db->insert('nx_sessions', ['id' => hash('sha256', 'other-session'), 'user_id' => $user->id, 'ip' => '203.0.113.9', 'user_agent' => $phone, 'payload' => '{}', 'created_at' => $now, 'last_activity' => $now]);
        $this->db->insert('nx_login_history', ['user_id' => $user->id, 'identifier' => $user->email, 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'success' => 0, 'reason' => 'invalid_credentials', 'created_at' => $now]);
        $this->db->insert('nx_login_history', ['user_id' => $user->id, 'identifier' => $user->email, 'ip' => '203.0.113.9', 'user_agent' => '<script>alert(1)</script>', 'success' => 1, 'reason' => null, 'created_at' => $now]);

        $this->actingAs($user);
        $page = $this->get('/account/security')->body();
        self::assertStringContainsString('<span class="acct-device" title="' . htmlspecialchars($phone, ENT_QUOTES) . '">Safari on iPhone</span>', $page);
        self::assertStringContainsString('>Edge on Windows</span>', $page);
        self::assertStringContainsString('>Automated client</span> <span class="ui-badge" data-tone="info">this device</span>', $page, 'The test client of the current session.');
        self::assertStringContainsString('title="&lt;script&gt;alert(1)&lt;/script&gt;">Unknown device</span>', $page, 'Escaped raw string, generic label.');
        self::assertStringNotContainsString('<script>alert(1)</script>', $page);
        self::assertStringContainsString('Invalid credentials', $page);
        self::assertStringContainsString('href="/account/two-factor/setup"', $page, 'Setup link present.');
        self::assertStringContainsString('<ol class="ui-steps">', $page);
        self::assertStringContainsString('action="/account/sessions/logout-others"', $page);

        // German wording of the summary.
        $this->db->update('nx_users', ['language' => 'de'], ['id' => $user->id]);
        self::assertStringContainsString('Safari unter iPhone', $this->get('/account/security')->body());
    }

    public function testTwoFactorSetupPageUsesTheStepsAndBreadcrumbs(): void
    {
        $this->actingAs($this->createUser(Role::CUSTOMER));
        $page = $this->get('/account/two-factor/setup')->body();
        self::assertStringContainsString('<ol class="ui-steps">', $page);
        self::assertStringContainsString('href="/account/security"', $page);
        self::assertStringContainsString('name="code"', $page);
        self::assertStringContainsString('name="password"', $page);
        self::assertStringContainsString('src="data:image/svg+xml;base64,', $page);
    }
}
