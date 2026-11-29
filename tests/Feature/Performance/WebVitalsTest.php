<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Performance;

use Nebrix\Auth\Role;
use Nebrix\Http\Response;
use Nebrix\Performance\WebVitals;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\MarketingTestHelpers;

/**
 * Web Vitals of real visitors: the measurement script per settings, the
 * beacon endpoint (validation, origin, bots, rate limit, sampling setting,
 * aggregation without personal data) and Admin → Performance.
 */
final class WebVitalsTest extends FeatureTestCase
{
    use MarketingTestHelpers;

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    /**
     * @param array<string, mixed>|string $payload
     */
    private function beacon(array|string $payload, string $userAgent = self::BROWSER, ?string $origin = 'http://localhost'): Response
    {
        $this->serverOverrides = ['HTTP_USER_AGENT' => $userAgent] + ($origin !== null ? ['HTTP_ORIGIN' => $origin] : []);
        try {
            return $this->postRaw('/rum', is_string($payload) ? $payload : (string) json_encode($payload), ['Content-Type' => 'text/plain;charset=UTF-8']);
        } finally {
            $this->serverOverrides = [];
        }
    }

    /**
     * @return array<string, int> "page metric bucket" => samples
     */
    private function stored(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT `page`, `metric`, `bucket`, `samples` FROM `nx_web_vitals` ORDER BY `page`, `metric`') as $row) {
            $rows[$row['page'] . ' ' . $row['metric'] . ' ' . $row['bucket']] = (int) $row['samples'];
        }

        return $rows;
    }

    public function testSignedInPagesCarryTheScriptAndTheWebsiteOnlyWhenSwitchedOn(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        self::assertStringNotContainsString('rum.js', $this->get('/')->body(), 'Public website: off by default.');
        self::assertStringNotContainsString('rum.js', $this->get('/login')->body(), 'Visitors who are not signed in: off by default.');

        $this->actingAs($this->createUser());
        self::assertMatchesRegularExpression('#<script src="/assets/js/rum\.js\?v=[a-f0-9]{8}" defer data-endpoint="/rum" data-page="/dashboard" data-rate="10"></script>#', $this->get('/dashboard')->body());
        $settings->set('performance.rum_sample_percent', 25);
        self::assertStringNotContainsString('rum.js', $this->get('/products')->body(), 'Website pages: off by default, also for signed-in users.');

        $settings->set('performance.rum_website', true);
        self::assertStringContainsString('data-page="/products" data-rate="25"', $this->get('/products')->body());
        $settings->set('performance.rum_enabled', false);
        self::assertStringNotContainsString('rum.js', $this->get('/dashboard')->body());
        self::assertLessThanOrEqual(2048, filesize(dirname(__DIR__, 3) . '/public/assets/js/rum.js'), 'At most 2 KB, no library.');
    }

    public function testBeaconsAreAggregatedWithoutPersonalData(): void
    {
        $this->actingAs($this->createUser());
        $response = $this->beacon(['p' => '/dashboard', 'lcp' => 1900, 'cls' => 0, 'inp' => 180, 'ttfb' => 120]);
        self::assertSame(204, $response->status());
        self::assertSame([], $response->cookies(), 'No cookies.');
        $this->beacon(['p' => '/dashboard', 'lcp' => 2600, 'cls' => 120, 'inp' => 520, 'fid' => 30]);
        self::assertSame([
            '/dashboard cls 0' => 1, '/dashboard cls 6' => 1, '/dashboard fid 0' => 1, '/dashboard inp 3' => 1, '/dashboard inp 8' => 1,
            '/dashboard lcp 14' => 1, '/dashboard lcp 16' => 1, '/dashboard ttfb 2' => 1,
        ], $this->stored());
        self::assertSame(['day', 'page', 'metric', 'bucket', 'samples'], array_column($this->db->fetchAll('SHOW COLUMNS FROM `nx_web_vitals`'), 'Field'), 'Only aggregates: no address, user, agent or URL.');

        // Page types of real routes only: other names are dropped, not stored.
        self::assertSame(204, $this->beacon(['p' => '/services/12345', 'lcp' => 900])->status());
        self::assertSame(204, $this->beacon(['p' => '/made-up/{page}', 'lcp' => 900])->status());
        self::assertCount(8, $this->stored());
        self::assertSame(204, $this->beacon(['p' => '/services/{id}', 'lcp' => 900])->status());
        self::assertSame(1, $this->stored()['/services/{id} lcp 10'] ?? 0);
    }

    public function testInvalidForeignAndBotBeaconsAreRejected(): void
    {
        $this->actingAs($this->createUser());
        foreach (['not json', '[]', '{"p": 5, "lcp": 1}', '{"p": "/dashboard"}', '{"p": "/dashboard", "lcp": -1}', '{"p": "/dashboard", "lcp": 1.5}',
            '{"p": "/dashboard", "lcp": "100"}', '{"p": "/dashboard", "lcp": 100, "url": "/dashboard?id=1"}', '{"p": "/dashboard", "lcp": 100, "user": 1}', str_repeat(' ', 1025) . '{}', ''] as $payload) {
            self::assertSame(400, $this->beacon($payload)->status(), $payload);
        }
        self::assertSame(403, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, 'https://evil.example')->status());
        self::assertSame(403, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, 'null')->status());
        foreach (['Googlebot/2.1 (+http://www.google.com/bot.html)', 'Mozilla/5.0 (X11; Linux x86_64) HeadlessChrome/130.0 Safari/537.36', 'Chrome-Lighthouse', 'curl/8.5.0', ''] as $bot) {
            self::assertSame(204, $this->beacon(['p' => '/dashboard', 'lcp' => 100], $bot)->status(), $bot);
        }
        self::assertSame([], $this->stored(), 'Neither foreign origins nor bots are counted.');
        self::assertSame(204, $this->beacon(['p' => '/dashboard', 'lcp' => 100])->status());
        self::assertSame(['/dashboard lcp 1' => 1], $this->stored());
        // Implausible values are dropped.
        $this->beacon(['p' => '/dashboard', 'lcp' => 999999]);
        self::assertSame(['/dashboard lcp 1' => 1], $this->stored());
    }

    /**
     * Regression (security review): POST /rum accepted fake measurements –
     * beacons without Origin (any script) and page types of the
     * administration from customers and visitors.
     */
    public function testBeaconsNeedAMatchingOriginAndAdminPagesAStaffSession(): void
    {
        $this->actingAs($this->createUser());
        self::assertSame(403, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, null)->status(), 'Browsers send Origin with every POST; scripts that leave it out are refused.');
        self::assertSame(403, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, '')->status());
        self::assertSame(403, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, 'http://localhost:8080')->status(), 'Another port.');
        self::assertSame(403, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, 'https://localhost')->status(), 'Another scheme.');
        self::assertSame(403, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, 'http://localhost.evil.example')->status());
        self::assertSame(403, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, 'http://user@localhost')->status());
        self::assertSame([], $this->stored());
        self::assertSame(204, $this->beacon(['p' => '/dashboard', 'lcp' => 100], self::BROWSER, 'http://LOCALHOST:80')->status(), 'Same origin, spelled differently.');
        self::assertSame(['/dashboard lcp 1' => 1], $this->stored());

        // Page types of the administration: customers and visitors cannot report them.
        self::assertSame(204, $this->beacon(['p' => '/admin/performance', 'lcp' => 100])->status());
        self::assertSame(204, $this->beacon(['p' => '/admin/services/{id}', 'lcp' => 100])->status());
        $this->app->container()->get(SettingsRepository::class)->set('performance.rum_website', true);
        $this->cookies = [];
        self::assertSame(204, $this->beacon(['p' => '/admin/performance', 'lcp' => 100])->status());
        self::assertSame(['/dashboard lcp 1' => 1], $this->stored(), 'Not counted.');

        $this->actingAs($this->staffWith(['services.view']));
        self::assertSame(204, $this->beacon(['p' => '/admin/services/{id}', 'lcp' => 100])->status());
        self::assertSame(['/admin/services/{id} lcp 1' => 1, '/dashboard lcp 1' => 1], $this->stored(), 'Staff sessions report pages of the administration.');
    }

    public function testVisitorsAreOnlyCountedWhenTheWebsiteMeasurementIsOn(): void
    {
        self::assertSame(204, $this->beacon(['p' => '/products/{page}', 'lcp' => 1200])->status());
        self::assertSame(204, $this->beacon(['p' => '/login', 'lcp' => 1200])->status());
        self::assertSame([], $this->stored(), 'Off by default for visitors and the website.');
        $this->app->container()->get(SettingsRepository::class)->set('performance.rum_website', true);
        $this->beacon(['p' => '/products/{page}', 'lcp' => 1200]);
        $this->beacon(['p' => '/login', 'lcp' => 1200]);
        self::assertSame(['/login lcp 11' => 1, '/products/{page} lcp 11' => 1], $this->stored());
    }

    public function testBeaconsAreRateLimitedPerNetwork(): void
    {
        $this->actingAs($this->createUser());
        for ($i = 0; $i < 60; $i++) {
            self::assertSame(204, $this->beacon(['p' => '/dashboard', 'ttfb' => 100])->status());
        }
        self::assertSame(429, $this->beacon(['p' => '/dashboard', 'ttfb' => 100])->status());
        $this->clientIp = '198.51.100.99';
        self::assertSame(204, $this->beacon(['p' => '/dashboard', 'ttfb' => 100])->status(), 'Another client (IPv4 address, IPv6 /64) has its own allowance.');
        self::assertSame(61, array_sum($this->stored()));
    }

    public function testP75AndRatingsFromTheHistograms(): void
    {
        // 4 values ≤ 1000 ms, then 2, 1 and 1 in higher ranges: p75 lies in (1200, 1500].
        $summary = WebVitals::summary('lcp', [10 => 4, 11 => 2, 12 => 1, 18 => 1]);
        self::assertSame(8, $summary['samples']);
        self::assertEqualsWithDelta(1200.0, (float) $summary['p75'], 0.001);
        self::assertSame([0.875, 0.0], [$summary['good'], $summary['poor']], '7 good, 1 needs improvement.');
        self::assertSame(['p75' => null, 'good' => 0.0, 'poor' => 0.0, 'samples' => 0], WebVitals::summary('cls', []));
        self::assertSame(0.0, WebVitals::summary('cls', [0 => 10])['p75']);
        self::assertSame(1.0, WebVitals::summary('inp', [WebVitals::bucket('inp', 900) => 3])['poor']);
        self::assertSame(30000.0, WebVitals::summary('lcp', [WebVitals::bucket('lcp', 50000) => 2])['p75'], 'The open range reports its lower bound.');
        self::assertSame([0, 3, 4, 4, 26], [WebVitals::bucket('lcp', 0), WebVitals::bucket('lcp', 200), WebVitals::bucket('lcp', 201), WebVitals::bucket('lcp', 250), WebVitals::bucket('lcp', 40000)]);
    }

    public function testAdminPageNeedsTheSystemSettingsPermission(): void
    {
        $this->app->container()->get(WebVitals::class)->record('/dashboard', ['lcp' => 1800, 'inp' => 150, 'cls' => 20, 'ttfb' => 200]);
        $this->actingAs($this->staffWith(['dashboard.view']));
        self::assertSame(403, $this->get('/admin/performance')->status());
        self::assertSame(403, $this->post('/admin/performance/cache/clear')->status());
        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->get('/admin/performance')->status());

        $staff = $this->staffWith(['settings.system']);
        $this->actingAs($staff);
        $page = $this->get('/admin/performance');
        self::assertSame(200, $page->status());
        self::assertStringContainsString('<code>/dashboard</code>', $page->body());
        self::assertStringContainsString('1.7 s', $page->body(), 'p75 of one value in (1500, 1800]: interpolated.');
        self::assertStringContainsString('no-store', (string) $page->header('Cache-Control'));
        $this->assertRedirect($this->post('/admin/performance/cache/clear'), '/admin/performance');
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'performance.cache_cleared' AND actor_id = ?", [$staff->id]));
    }
}
