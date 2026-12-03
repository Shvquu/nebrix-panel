<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Account;

use Nebrix\Auth\Role;
use Nebrix\Tests\FeatureTestCase;

/**
 * Account › Settings (redesign phase 5.8): language, theme cookie and the
 * credit auto-pay switch – with the same rules the profile form used; e-mail
 * address and password cannot be changed there.
 */
final class SettingsPageTest extends FeatureTestCase
{
    public function testGuestsAreSentToTheSignInAndTheNavigationLinksThePage(): void
    {
        self::assertTrue($this->get('/account/settings')->isRedirect());
        self::assertSame(419, $this->post('/account/settings', ['language' => 'de', 'theme' => 'dark'], false)->status());

        $this->actingAs($this->createUser());
        $page = $this->get('/account/settings');
        self::assertSame(200, $page->status());
        $body = $page->body();
        self::assertStringContainsString('class="ui-nav__link is-active" href="/account/settings" aria-current="page"', $body, 'Sidebar entry ACCOUNT › Settings.');
        self::assertStringContainsString('<nav class="ui-tabs ui-tabs--scroll acct-nav" aria-label="Account">', $body);
        self::assertStringContainsString('href="/account/settings" class="is-active" aria-current="page">Settings</a>', $body);
        self::assertStringContainsString('name="language"', $body);
        self::assertStringContainsString('name="theme" value="system" checked', $body, 'No cookie: the device setting is selected.');
        self::assertStringContainsString('name="auto_pay_credit" value="1" checked', $body, 'On by default.');
        self::assertStringContainsString('action="/dashboard/layout/reset" data-confirm=', $body);
        self::assertStringContainsString('href="/account/notifications"', $body);
        self::assertStringContainsString('href="/notifications"', $body);
        self::assertStringNotContainsString('name="email"', $body, 'No e-mail field.');
        self::assertStringNotContainsString('name="password"', $body, 'No password field.');
        self::assertDoesNotMatchRegularExpression('#\sstyle="#', $body);
    }

    public function testSavingWritesLanguageAutoPayAndTheThemeCookie(): void
    {
        $user = $this->createUser(Role::CUSTOMER, ['language' => 'en']);
        $this->actingAs($user);

        $response = $this->post('/account/settings', ['language' => 'de', 'theme' => 'dark', 'auto_pay_credit' => '1', 'email' => 'attacker@example.test', 'password' => 'Hacked-Password-123', 'first_name' => 'Nope']);
        $this->assertRedirect($response, '/account/settings');
        $cookie = $response->cookies()[0];
        self::assertSame(['nx_theme', 'dark'], [$cookie['name'], $cookie['value']]);
        self::assertFalse($cookie['options']['httponly'], 'ui/shell.js keeps writing the cookie.');
        self::assertSame('Lax', $cookie['options']['samesite']);
        self::assertGreaterThan(time() + 300 * 86400, $cookie['options']['expires']);

        $row = $this->db->fetchOne('SELECT * FROM nx_users WHERE id = ?', [$user->id]);
        self::assertNotNull($row);
        self::assertSame(['de', 1, $user->email, 'Test'], [$row['language'], (int) $row['auto_pay_credit'], $row['email'], $row['first_name']], 'Only the three settings change.');
        self::assertSame($user->passwordHash, $row['password_hash']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'account.settings_updated' AND actor_id = ?", [$user->id]));

        // The page reflects the cookie and the interface switches to German.
        $this->cookies['nx_theme'] = 'dark';
        $page = $this->get('/account/settings')->body();
        self::assertStringContainsString('name="theme" value="dark" checked', $page);
        self::assertStringContainsString('<html lang="de" data-theme="dark"', $page);
        self::assertStringContainsString('Einstellungen', $page);

        // "system" is stored as a choice of its own; the switch off is stored as 0.
        $response = $this->post('/account/settings', ['language' => 'de', 'theme' => 'system']);
        $cookie = $response->cookies()[0];
        self::assertSame(['nx_theme', 'system'], [$cookie['name'], $cookie['value']]);
        self::assertGreaterThan(time(), $cookie['options']['expires']);

        // It wins over the operator's default theme; without a cookie the default is shown as the choice.
        $this->app->container()->get(\Nebrix\Settings\SettingsRepository::class)->set('branding.default_theme', 'dark');
        $this->cookies['nx_theme'] = 'system';
        $page = $this->get('/account/settings')->body();
        self::assertStringContainsString('name="theme" value="system" checked', $page);
        self::assertStringContainsString('<html lang="de" data-theme="system"', $page);
        unset($this->cookies['nx_theme']);
        $page = $this->get('/account/settings')->body();
        self::assertStringContainsString('name="theme" value="dark" checked', $page);
        self::assertStringContainsString('<html lang="de" data-theme="dark"', $page);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT auto_pay_credit FROM nx_users WHERE id = ?', [$user->id]));
    }

    public function testInvalidValuesAreRejected(): void
    {
        $user = $this->createUser(Role::CUSTOMER, ['language' => 'en']);
        $this->actingAs($user);

        foreach ([['language' => 'fr', 'theme' => 'dark'], ['language' => 'de', 'theme' => 'sepia'], ['theme' => 'dark'], ['language' => 'de']] as $input) {
            $response = $this->post('/account/settings', $input);
            self::assertTrue($response->isRedirect(), json_encode($input, JSON_THROW_ON_ERROR));
            self::assertSame([], $response->cookies(), 'No cookie on validation errors.');
        }
        self::assertSame('en', $this->db->fetchValue('SELECT language FROM nx_users WHERE id = ?', [$user->id]));
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'account.settings_updated'"));

        // The profile keeps the personal data and leaves the preferences alone.
        $this->post('/account/profile', ['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        $row = (array) $this->db->fetchOne('SELECT first_name, language, auto_pay_credit FROM nx_users WHERE id = ?', [$user->id]);
        self::assertSame(['Ada', 'en', 1], [$row['first_name'], $row['language'], (int) $row['auto_pay_credit']]);
        $this->post('/account/profile', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'language' => 'de']);
        self::assertSame('de', $this->db->fetchValue('SELECT language FROM nx_users WHERE id = ?', [$user->id]), 'Forms that still send the language keep working.');
        self::assertStringNotContainsString('name="language"', $this->get('/account/profile')->body(), 'The profile form no longer carries the preferences.');
        self::assertStringNotContainsString('name="auto_pay_credit"', $this->get('/account/profile')->body());
    }
}
