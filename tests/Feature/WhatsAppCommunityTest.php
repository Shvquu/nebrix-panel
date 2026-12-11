<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Auth\Role;
use Nebrix\Community\WhatsAppCommunity;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Invitation to the provider's WhatsApp community or channel: join page with
 * QR code, dashboard widget, website footer and status page links. Nothing
 * is sent to WhatsApp, the panel only links to the invitation.
 */
final class WhatsAppCommunityTest extends FeatureTestCase
{
    use Dashboard\DashboardHelpers;

    private const COMMUNITY = 'https://chat.whatsapp.com/AbCdEfGhIjKlMnOpQrSt12';
    private const CHANNEL = 'https://whatsapp.com/channel/0029VaAbCdEfGhIjKlMn0P1q';

    private SettingsRepository $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
    }

    private function saveWhatsApp(array $fields): void
    {
        $this->post('/admin/settings/marketing', ['group' => 'whatsapp'] + $fields + [
            'whatsapp__show_dashboard' => '1', 'whatsapp__show_website' => '1', 'whatsapp__show_status' => '1',
        ]);
        $this->settings->flush();
    }

    public function testWithoutInvitationNothingIsOffered(): void
    {
        self::assertSame(404, $this->get('/whatsapp')->status());

        $this->actingAs($this->createUser());
        $dashboard = $this->get('/dashboard')->body();
        self::assertStringNotContainsString('data-widget="whatsapp"', $dashboard);
        self::assertStringNotContainsString('chat.whatsapp.com', $dashboard);
        self::assertStringNotContainsString('href="/whatsapp"', $this->get('/status')->body());
    }

    public function testAdminCanOnlyStoreWhatsAppInvitationLinks(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));

        foreach ([
            'https://evil.example/chat.whatsapp.com/AbCdEfGhIjKlMnOp',
            'http://chat.whatsapp.com/AbCdEfGhIjKlMnOpQr',
            'https://chat.whatsapp.com/AbCdEfGhIjKlMnOpQr?x=<script>',
            'https://chat.whatsapp.com.evil.example/AbCdEfGhIjKlMnOpQr',
            'javascript:alert(1)',
        ] as $bad) {
            $this->saveWhatsApp(['whatsapp__invite_url' => $bad]);
            self::assertSame('', $this->settings->string('whatsapp.invite_url'), $bad . ' must be rejected.');
        }

        $this->saveWhatsApp(['whatsapp__invite_url' => self::COMMUNITY]);
        self::assertSame(self::COMMUNITY, $this->settings->string('whatsapp.invite_url'));

        $this->saveWhatsApp(['whatsapp__invite_url' => self::CHANNEL]);
        self::assertSame(self::CHANNEL, $this->settings->string('whatsapp.invite_url'));

        $page = $this->get('/admin/settings/marketing')->body();
        self::assertStringContainsString('name="whatsapp__invite_url"', $page);
    }

    public function testStoredForeignLinkIsNeverRendered(): void
    {
        // A value that bypassed the form (e.g. written directly to the database) is ignored as well.
        $this->settings->set('whatsapp.invite_url', 'https://evil.example/join');
        self::assertFalse($this->app->container()->get(WhatsAppCommunity::class)->enabled());
        self::assertSame(404, $this->get('/whatsapp')->status());
    }

    public function testJoinPageOfACommunity(): void
    {
        $this->settings->set('whatsapp.invite_url', self::COMMUNITY);

        $response = $this->get('/whatsapp');
        self::assertSame(200, $response->status());
        $body = $response->body();
        self::assertStringContainsString('Join our WhatsApp community', $body);
        self::assertStringContainsString('href="' . self::COMMUNITY . '" target="_blank" rel="noopener noreferrer"', $body);
        self::assertMatchesRegularExpression('#<img src="data:image/svg\+xml;base64,[A-Za-z0-9+/=]+" alt="QR code of the invitation link"#', $body);
        self::assertStringContainsString('The admins of the community can see your phone number', $body);
        self::assertStringContainsString('Important notices about your contracts still reach you by e-mail.', $body);
        self::assertStringContainsString('Back to the website', $body, 'Guests return to the website.');
        self::assertNoInlineCode($body);

        $svg = base64_decode((string) preg_replace('#^.*data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)".*$#s', '$1', $body), true);
        self::assertIsString($svg);
        self::assertStringStartsWith('<?xml', $svg);
        self::assertStringNotContainsString('<script', $svg);
    }

    public function testJoinPageOfAChannelWithOwnTextInGerman(): void
    {
        $this->settings->set('whatsapp.invite_url', self::CHANNEL);
        $this->settings->set('whatsapp.text', 'Alle News zu <b>Nebrix</b>.');
        $user = $this->createUser();
        $this->db->update('nx_users', ['language' => 'de'], ['id' => $user->id]);
        $this->actingAs($user);

        $body = $this->get('/whatsapp')->body();
        self::assertStringContainsString('Folgen Sie unserem WhatsApp-Kanal', $body);
        self::assertStringContainsString('In WhatsApp folgen', $body);
        self::assertStringContainsString('die Admins des Kanals sehen Ihre Telefonnummer nicht', $body);
        self::assertStringContainsString('Alle News zu &lt;b&gt;Nebrix&lt;/b&gt;.', $body, 'Own text is escaped.');
        self::assertStringContainsString('Zurück zum Panel', $body);
    }

    public function testDashboardWidgetFooterAndStatusLinks(): void
    {
        $this->settings->set('whatsapp.invite_url', self::COMMUNITY);
        $this->actingAs($this->createUser());

        $dashboard = $this->get('/dashboard')->body();
        self::assertStringContainsString('data-widget="whatsapp"', $dashboard);
        self::assertStringContainsString('id="widget-whatsapp-title"', $dashboard);
        self::assertStringContainsString('href="' . self::COMMUNITY . '"', $dashboard);
        self::assertStringContainsString('href="/whatsapp"', $dashboard);
        self::assertNoInlineCode($dashboard);

        self::assertStringContainsString('href="/whatsapp"', $this->get('/status')->body());
        self::assertStringContainsString('<a href="/whatsapp">News on WhatsApp</a>', $this->get('/')->body());

        $this->settings->set('whatsapp.show_dashboard', false);
        $this->settings->set('whatsapp.show_status', false);
        $this->settings->set('whatsapp.show_website', false);
        self::assertStringNotContainsString('data-widget="whatsapp"', $this->get('/dashboard')->body());
        self::assertStringNotContainsString('href="/whatsapp"', $this->get('/status')->body());
        self::assertStringNotContainsString('href="/whatsapp"', $this->get('/')->body());
        self::assertSame(200, $this->get('/whatsapp')->status(), 'The join page stays reachable while a link is set.');
    }

    public function testCustomerCanHideTheWidget(): void
    {
        $this->settings->set('whatsapp.invite_url', self::COMMUNITY);
        $this->actingAs($this->createUser());

        $this->post('/dashboard/layout', ['order' => ['services', 'whatsapp'], 'visible' => ['services']]);
        self::assertStringNotContainsString('data-widget="whatsapp"', $this->get('/dashboard')->body());
        self::assertStringContainsString('value="whatsapp"', $this->get('/dashboard')->body(), 'Offered in the customize panel.');
    }
}
