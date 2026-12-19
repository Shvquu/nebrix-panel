<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Website\SocialLinks;

/**
 * Footer of the website: sorted columns and the social media profiles
 * (Settings → Marketing → Social media).
 */
final class WebsiteFooterTest extends FeatureTestCase
{
    private SettingsRepository $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->settings->set('website.enabled', true);
    }

    private function footer(string $page): string
    {
        $start = strpos($page, '<footer class="site-footer">');
        self::assertNotFalse($start);

        return substr($page, $start);
    }

    public function testFooterIsSortedIntoColumns(): void
    {
        $footer = $this->footer($this->get('/')->body());
        // "Company" is left out while none of its pages (about, blog, …) is switched on.
        self::assertStringNotContainsString('<h3>Our company</h3>', $footer);
        $this->settings->set('blog.enabled', true);
        $footer = $this->footer($this->get('/')->body());
        foreach (['Our company', 'Help &amp; support', 'Legal'] as $heading) {
            self::assertStringContainsString('<h3>' . $heading . '</h3>', $footer);
        }
        self::assertLessThan(strpos($footer, '<h3>Legal</h3>'), strpos($footer, '<h3>Help &amp; support</h3>'));
        self::assertStringContainsString('href="/status"', $footer);
        self::assertStringContainsString('href="/withdraw-contract"', $footer);
        // Without profiles there is no social media block.
        self::assertStringNotContainsString('site-social', $footer);
    }

    public function testStatusPageIsNotListedAsAProduct(): void
    {
        $page = $this->get('/')->body();
        self::assertStringNotContainsString('<a class="site-dd-item" href="/status">', $page);
    }

    public function testSocialLinksAreSavedAndShownAsClickableIcons(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('name="social__youtube"', $this->get('/admin/settings/marketing')->body());

        // Only addresses of the network's own domain are accepted.
        foreach (['youtube' => 'https://evil.example/@nebrix', 'x' => 'http://x.com/nebrix', 'tiktok' => 'https://tiktok.com.evil.example/@x', 'instagram' => 'javascript:alert(1)'] as $network => $bad) {
            $this->post('/admin/settings/marketing', ['group' => 'social', 'social__' . $network => $bad]);
            $this->settings->flush();
            self::assertSame('', $this->settings->string('social.' . $network), $bad . ' must be rejected.');
        }

        $this->post('/admin/settings/marketing', [
            'group' => 'social',
            'social__x' => 'https://x.com/nebrix',
            'social__youtube' => 'https://www.youtube.com/@nebrix',
            'social__instagram' => 'https://www.instagram.com/nebrix.net/',
            'social__tiktok' => 'https://www.tiktok.com/@nebrix',
            'social__discord' => 'https://discord.gg/abc123',
        ]);
        $this->settings->flush();
        self::assertSame('https://www.tiktok.com/@nebrix', $this->settings->string('social.tiktok'));

        $this->cookies = [];
        $footer = $this->footer($this->get('/')->body());
        self::assertStringContainsString('<ul class="site-social"', $footer);
        foreach (['https://x.com/nebrix' => 'X (Twitter)', 'https://www.youtube.com/@nebrix' => 'YouTube', 'https://www.instagram.com/nebrix.net/' => 'Instagram', 'https://www.tiktok.com/@nebrix' => 'TikTok', 'https://discord.gg/abc123' => 'Discord'] as $url => $label) {
            self::assertStringContainsString('<a href="' . $url . '" target="_blank" rel="noopener me" aria-label="' . $label . '"', $footer);
        }
        // Order of the footer: Discord first, as in SocialLinks::NETWORKS.
        self::assertLessThan(strpos($footer, 'youtube.com'), strpos($footer, 'discord.gg'));

        // The status page and the structured data name the profiles, too.
        self::assertStringContainsString('https://www.youtube.com/@nebrix', $this->get('/status')->body());
        preg_match('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $this->get('/')->body(), $ld);
        self::assertStringContainsString('x.com', $ld[1] ?? '', 'sameAs of the organization');
    }

    public function testPatternsAcceptCommonProfileAddresses(): void
    {
        $good = [
            'youtube' => ['https://youtube.com/@nebrix', 'https://www.youtube.com/channel/UC123', 'https://youtu.be/abc'],
            'x' => ['https://twitter.com/nebrix', 'https://x.com/nebrix'],
            'discord' => ['https://discord.com/invite/abc', 'https://discord.gg/abc'],
            'bluesky' => ['https://bsky.app/profile/nebrix.net'],
            'facebook' => ['https://www.facebook.com/nebrix'],
        ];
        foreach ($good as $network => $urls) {
            foreach ($urls as $url) {
                self::assertSame(1, preg_match(SocialLinks::pattern($network), $url), $url);
            }
        }
        foreach (['https://youtube.com.evil.example', 'https://evilyoutube.com/x', 'https://youtube.com@evil.example', 'https://youtube.com/" onmouseover="x'] as $bad) {
            self::assertSame(0, preg_match(SocialLinks::pattern('youtube'), $bad), $bad);
        }
    }
}
