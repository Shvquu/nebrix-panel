<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Imprint, privacy policy and terms as own pages (/impressum, /datenschutz,
 * /agb): edited under Admin → Configuration → Legal texts, safe Markdown,
 * links everywhere replace the external addresses, also without website.
 */
final class LegalPagesTest extends FeatureTestCase
{
    private SettingsRepository $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->settings->set('website.enabled', true);
    }

    public function testPagesDoNotExistWithoutText(): void
    {
        foreach (['/impressum', '/datenschutz', '/agb'] as $path) {
            self::assertSame(404, $this->get($path)->status(), $path);
        }
        self::assertStringNotContainsString('href="/impressum"', $this->get('/')->body());
    }

    public function testAdminWritesTheTextsAndTheyAreAudited(): void
    {
        $this->settings->set('general.company_name', 'Nebrix Hosting');
        $this->settings->set('general.company_address', "Musterstraße 1\n12345 Musterstadt");
        $this->actingAs($this->createUser(Role::ADMIN));

        $page = $this->get('/admin/legal');
        self::assertSame(200, $page->status());
        // A draft of the imprint from the company details, not saved yet.
        self::assertStringContainsString('Angaben gemäß § 5 DDG', $page->body());
        self::assertStringContainsString('Musterstraße 1', $page->body());
        self::assertSame(404, $this->get('/impressum')->status());

        // The unchanged suggestion with its [placeholders] is not saved.
        $this->post('/admin/legal/imprint', ['text' => "Nebrix Hosting\n[Inhaber bzw. Geschäftsführer]"]);
        $this->settings->flush();
        self::assertSame('', $this->settings->string('legal.imprint_text'));

        $this->post('/admin/legal/imprint', ['text' => "## Angaben\nNebrix Hosting  \nMusterstraße 1"]);
        $this->post('/admin/legal/privacy', ['text' => "## Datenschutz\nWir verarbeiten **wenig** Daten."]);
        $this->post('/admin/legal/terms', ['text' => "## § 1 Geltung\nDiese AGB gelten."]);
        $this->settings->flush();
        self::assertSame("## Datenschutz\nWir verarbeiten **wenig** Daten.", $this->settings->string('legal.privacy_text'));
        self::assertSame(3, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'settings.legal_text_updated'"));

        $body = $this->get('/datenschutz')->body();
        self::assertStringContainsString('<h1>Privacy policy</h1>', $body);
        self::assertStringContainsString('<strong>wenig</strong>', $body);
        self::assertStringContainsString('Last updated:', $body);
        self::assertSame(200, $this->get('/agb')->status());

        // Empty text takes the page offline.
        $this->post('/admin/legal/terms', ['text' => '']);
        $this->settings->flush();
        self::assertSame(404, $this->get('/agb')->status());

        self::assertSame(404, $this->post('/admin/legal/unknown', ['text' => 'x'])->status());
    }

    public function testOnlyStaffWithGeneralSettingsMayEdit(): void
    {
        $this->actingAs($this->createUser(Role::SUPPORT));
        self::assertSame(403, $this->get('/admin/legal')->status());
        self::assertSame(403, $this->post('/admin/legal/imprint', ['text' => 'x'])->status());
        $this->settings->flush();
        self::assertSame('', $this->settings->string('legal.imprint_text'));
    }

    public function testHtmlIsShownAsText(): void
    {
        $this->settings->set('legal.imprint_text', "Hallo <script>alert(1)</script> <img src=x onerror=alert(1)>\n\n[x](javascript:alert(1))");
        $body = $this->get('/impressum')->body();
        self::assertStringNotContainsString('<script>alert', $body);
        self::assertStringNotContainsString('<img src=x', $body);
        self::assertStringNotContainsString('href="javascript:', $body);
    }

    public function testOwnPagesReplaceExternalAddressesEverywhere(): void
    {
        $this->settings->set('general.imprint_url', 'https://example.com/impressum');
        $this->settings->set('general.privacy_url', 'https://example.com/datenschutz');
        $this->settings->set('legal.privacy_text', 'Datenschutz');

        $home = $this->get('/')->body();
        self::assertStringContainsString('href="/datenschutz"', $home);
        self::assertStringNotContainsString('https://example.com/datenschutz', $home);
        self::assertStringContainsString('href="https://example.com/impressum"', $home, 'Without a text the external address stays.');
        self::assertStringContainsString('href="/datenschutz"', $this->get('/register')->body());

        self::assertStringContainsString('/datenschutz</loc>', $this->get('/sitemap.xml')->body());
        self::assertStringContainsString('Allow: /datenschutz$', $this->get('/robots.txt')->body());
    }

    public function testPagesStayReachableWithoutWebsite(): void
    {
        $this->settings->set('website.enabled', false);
        $this->settings->set('legal.imprint_text', 'Impressum');
        self::assertSame(200, $this->get('/impressum')->status());
        self::assertStringContainsString('Allow: /impressum$', $this->get('/robots.txt')->body());
    }

    public function testPaymentPageWithKlarnaDraft(): void
    {
        $this->settings->set('payments.stripe.enabled', true);
        $this->settings->set('payments.paypal.enabled', false);
        self::assertSame(404, $this->get('/zahlungsarten')->status());
        $this->actingAs($this->createUser(Role::ADMIN));

        // The draft lists the enabled payment methods and the Klarna options.
        $page = $this->get('/admin/legal')->body();
        self::assertStringContainsString('/zahlungsarten', $page);
        self::assertStringContainsString('## Kreditkarte', $page);
        self::assertStringNotContainsString('## PayPal', $page);
        self::assertStringContainsString('### Rechnung', $page);
        self::assertStringContainsString('Achtung! Kreditaufnahme kostet Geld.', $page);

        $draft = $this->app->container()->get(\Nebrix\Website\LegalPages::class)->paymentDraft();
        $this->post('/admin/legal/payment', ['text' => $draft]);
        $this->settings->flush();
        self::assertSame(trim($draft), $this->settings->string('legal.payment_text'));

        $body = $this->get('/zahlungsarten')->body();
        self::assertStringContainsString('<h1>Payment methods</h1>', $body);
        self::assertStringContainsString('Klarna', $body);
        self::assertStringContainsString('href="/zahlungsarten"', $this->get('/')->body());
        self::assertStringContainsString('/zahlungsarten</loc>', $this->get('/sitemap.xml')->body());
    }

    public function testCancellationPolicyPage(): void
    {
        self::assertSame(404, $this->get('/widerruf')->status());
        self::assertStringNotContainsString('href="/widerruf"', $this->get('/')->body());
        $this->actingAs($this->createUser(Role::ADMIN));
        $admin = $this->get('/admin/legal')->body();
        self::assertStringContainsString('/widerruf', $admin);
        self::assertStringContainsString('/withdraw-contract', $admin);

        $this->post('/admin/legal/withdrawal', ['text' => "## A. Widerrufsbelehrung (Dienstleistungen)\n\nSie haben das Recht, binnen vierzehn Tagen ohne Angabe von Gründen diesen Vertrag zu widerrufen."]);
        $this->settings->flush();

        $body = $this->get('/widerruf')->body();
        self::assertStringContainsString('<h1>Cancellation policy</h1>', $body);
        self::assertStringContainsString('binnen vierzehn Tagen', $body);
        self::assertStringContainsString('href="/widerruf"', $this->get('/')->body());
        self::assertStringContainsString('href="/widerruf"', $this->get('/withdraw-contract')->body());
        self::assertStringContainsString('/widerruf</loc>', $this->get('/sitemap.xml')->body());
    }
}
