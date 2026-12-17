<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Guide page /ratgeber with the SEO blog of Holo AI: only Holo embed
 * scripts are accepted, the pasted HTML is never rendered, the page has its
 * own stylesheet (Holo injects no inline styles) and a policy that allows
 * only the script origin, plus navigation, sitemap and robots.txt.
 */
final class HoloBlogTest extends FeatureTestCase
{
    private const SCRIPT = 'https://prod-api-holo-ai.fly.dev/public/seo/embed/4ee8b152-42b3-4e56-b3b5-beb3443647a9.js';
    private const SNIPPET = "<div id=\"holo-blog\"></div>\n<script src=\"" . self::SCRIPT . "\" defer></script>";

    private SettingsRepository $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->settings->set('website.enabled', true);
    }

    private function save(string $code, string $label = ''): void
    {
        $this->post('/admin/settings/marketing', ['group' => 'holo', 'holo__embed_code' => $code, 'holo__nav_label' => $label]);
        $this->settings->flush();
    }

    public function testWithoutEmbedCodeThereIsNoGuidePage(): void
    {
        self::assertSame(404, $this->get('/ratgeber')->status());
        self::assertStringNotContainsString('href="/ratgeber"', $this->get('/')->body());
        self::assertStringNotContainsString('/ratgeber', $this->get('/sitemap.xml')->body());
    }

    public function testAdminCanPasteTheEmbedCodeOrTheScriptAddress(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));

        foreach ([
            'https://evil.example/public/seo/embed/4ee8b152-42b3-4e56-b3b5-beb3443647a9.js',
            'https://fly.dev.evil.example/public/seo/embed/4ee8b152-42b3-4e56-b3b5-beb3443647a9.js',
            'http://prod-api-holo-ai.fly.dev/public/seo/embed/4ee8b152-42b3-4e56-b3b5-beb3443647a9.js',
            self::SNIPPET . '<script>alert(1)</script>',
            '<div id="holo-blog" onclick="x()"></div>' . self::SCRIPT,
            'javascript:alert(1)',
        ] as $bad) {
            $this->save($bad);
            self::assertSame('', $this->settings->string('holo.embed_code'), $bad . ' must be rejected.');
        }

        $this->save(self::SNIPPET);
        self::assertSame(self::SNIPPET, $this->settings->string('holo.embed_code'));
        $this->save(self::SCRIPT);
        self::assertSame(self::SCRIPT, $this->settings->string('holo.embed_code'));

        self::assertStringContainsString('name="holo__embed_code"', $this->get('/admin/settings/marketing')->body());
    }

    public function testGuidePageEmbedsTheScriptInTheWebsiteDesign(): void
    {
        $this->settings->set('holo.embed_code', self::SNIPPET);

        $response = $this->get('/ratgeber');
        self::assertSame(200, $response->status());
        $body = $response->body();
        self::assertStringContainsString('<div id="holo-blog"', $body);
        self::assertSame(1, substr_count($body, 'id="holo-blog"'), 'The pasted HTML is not rendered, only the page container.');
        self::assertStringContainsString('<script src="' . self::SCRIPT . '" defer></script>', $body);
        self::assertStringContainsString('id="holo-blog-styles"', $body);
        self::assertStringContainsString('<h1>Guides</h1>', $body);
        self::assertStringContainsString('<link rel="canonical" href="', $body);
        self::assertStringContainsString('href="/ratgeber"', $body);

        $csp = (string) $response->header('Content-Security-Policy');
        self::assertStringContainsString("script-src 'self' https://prod-api-holo-ai.fly.dev", $csp);
        self::assertStringContainsString("connect-src 'self' https://prod-api-holo-ai.fly.dev", $csp);
        self::assertStringContainsString("img-src 'self' data: https:", $csp);
        self::assertStringContainsString("style-src 'self';", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);

        // Other pages keep the default policy.
        self::assertStringNotContainsString('fly.dev', (string) $this->get('/')->header('Content-Security-Policy'));
    }

    public function testArticleViewLeavesCanonicalAndStructuredDataToHolo(): void
    {
        $this->settings->set('holo.embed_code', self::SCRIPT);

        $body = $this->get('/ratgeber?post=minecraft-server-mieten')->body();
        self::assertStringNotContainsString('rel="canonical"', $body);
        self::assertStringNotContainsString('application/ld+json', $body);
        self::assertStringNotContainsString('<h1>', $body, 'The article heading of Holo is the only h1.');
        self::assertStringContainsString('<div id="holo-blog"', $body);
    }

    public function testOwnNameAndSearchEngines(): void
    {
        $this->settings->set('holo.embed_code', self::SCRIPT);
        $this->settings->set('holo.nav_label', 'Wissen');

        self::assertStringContainsString('<h1>Wissen</h1>', $this->get('/ratgeber')->body());
        self::assertStringContainsString('<span>Wissen</span>', $this->get('/')->body());
        self::assertStringContainsString('/ratgeber</loc>', $this->get('/sitemap.xml')->body());
        self::assertStringContainsString('Allow: /ratgeber', $this->get('/robots.txt')->body());
    }

    public function testStoredForeignScriptIsNeverLoaded(): void
    {
        $this->settings->set('holo.embed_code', '<script src="https://evil.example/x.js"></script>');
        self::assertSame(404, $this->get('/ratgeber')->status());
    }

    public function testWebsiteOffMeansNoGuidePage(): void
    {
        $this->settings->set('holo.embed_code', self::SCRIPT);
        $this->settings->set('website.enabled', false);
        self::assertSame(404, $this->get('/ratgeber')->status());
    }
}
