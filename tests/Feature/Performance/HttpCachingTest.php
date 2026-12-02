<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Performance;

use Nebrix\Auth\Role;
use Nebrix\Core\Config;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRepository;
use Nebrix\Http\Response;
use Nebrix\Repository\ProductRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\TemporaryFiles;

/**
 * Browser caching: ETag/304 for the public website pages of guests and for
 * public resources (sitemap, images, brand stylesheet), never for
 * signed-in users; versioned assets for the long-lived Apache rule; CSRF
 * tokens masked per response (compression/BREACH).
 */
final class HttpCachingTest extends FeatureTestCase
{
    private string $imageDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/nebrix-cache-games-' . bin2hex(random_bytes(4));
        $dir = $this->imageDir;
        $this->app->container()->set(GameImageStore::class, static fn ($c): GameImageStore => new GameImageStore($c->get(Config::class), $dir, false));
        $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'teamspeak', 'name' => 'TS Cache', 'slug' => 'ts-cache', 'price' => 1000, 'setup_fee' => 0, 'currency' => 'EUR', 'billing_cycle' => 'monthly',
            'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'provisioning_config' => ['slots' => 32],
        ]);
    }

    protected function tearDown(): void
    {
        TemporaryFiles::remove($this->imageDir);
        parent::tearDown();
    }

    private function getWith(string $path, string $ifNoneMatch): Response
    {
        $this->serverOverrides = ['HTTP_IF_NONE_MATCH' => $ifNoneMatch];
        try {
            return $this->get($path);
        } finally {
            $this->serverOverrides = [];
        }
    }

    public function testGuestWebsitePagesAreRevalidatedWith304(): void
    {
        $first = $this->get('/products/teamspeak');
        self::assertSame(200, $first->status());
        self::assertSame('private, no-cache', $first->header('Cache-Control'));
        $etag = (string) $first->header('ETag');
        self::assertMatchesRegularExpression('/^"[a-f0-9]{32}"$/', $etag);

        foreach ([$etag, 'W/' . $etag, substr($etag, 0, -1) . '-gzip"', substr($etag, 0, -1) . '-br"', '"other", ' . $etag] as $candidate) {
            $again = $this->getWith('/products/teamspeak', $candidate);
            self::assertSame([304, ''], [$again->status(), $again->body()], $candidate);
            self::assertSame($etag, $again->header('ETag'));
            self::assertSame('private, no-cache', $again->header('Cache-Control'));
        }
        self::assertSame(200, $this->getWith('/products/teamspeak', '"stale"')->status());

        // A new price is a new page: the browser gets it.
        $this->db->run("UPDATE nx_products SET price = 1500 WHERE slug = 'ts-cache'");
        $changed = $this->getWith('/products/teamspeak', $etag);
        self::assertSame(200, $changed->status());
        self::assertStringContainsString('€17.85', $changed->body());
        self::assertNotSame($etag, $changed->header('ETag'));
    }

    public function testSignedInUsersNeverGetStoredOrRevalidatedPages(): void
    {
        $etag = (string) $this->get('/products/teamspeak')->header('ETag');
        $this->actingAs($this->createUser());
        foreach (['/products/teamspeak', '/dashboard', '/store'] as $path) {
            $response = $this->getWith($path, $etag);
            self::assertSame(200, $response->status(), $path);
            self::assertSame('no-store, private', $response->header('Cache-Control'), $path);
            self::assertNull($response->header('ETag'), $path);
        }
        // Pages outside the public website stay no-store for guests too.
        $this->cookies = [];
        $login = $this->get('/login');
        self::assertSame('no-store, private', $login->header('Cache-Control'));
        self::assertNull($login->header('ETag'));
    }

    public function testPublicResourcesUseEtags(): void
    {
        $sitemap = $this->get('/sitemap.xml');
        self::assertSame('public, max-age=3600', $sitemap->header('Cache-Control'));
        self::assertSame(304, $this->getWith('/sitemap.xml', (string) $sitemap->header('ETag'))->status());

        $css = $this->get('/branding.css');
        self::assertSame(304, $this->getWith('/branding.css', (string) $css->header('ETag'))->status());

        $path = (string) tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true));
        $name = $this->app->container()->get(GameImageStore::class)->store(['tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);
        $game = $this->app->container()->get(GameRepository::class)->save(null, ['slug' => 'ark', 'name' => 'ARK', 'is_active' => 1, 'sort_order' => 0, 'image' => $name]);
        $image = $this->get('/media/games/' . $name);
        self::assertSame('public, max-age=31536000, immutable', $image->header('Cache-Control'), 'Random name per upload: immutable.');
        $notModified = $this->getWith('/media/games/' . $name, (string) $image->header('ETag'));
        self::assertSame([304, ''], [$notModified->status(), $notModified->body()]);

        // Staff preview of an inactive game's image: private, never revalidated from a shared cache.
        $this->db->update('nx_games', ['is_active' => 0], ['id' => $game]);
        $this->actingAs($this->createUser(Role::ADMIN));
        $private = $this->getWith('/media/games/' . $name, (string) $image->header('ETag'));
        self::assertSame([200, 'private, no-store'], [$private->status(), $private->header('Cache-Control')]);
        self::assertNull($private->header('ETag'));
    }

    public function testAssetsAreVersionedForTheImmutableRule(): void
    {
        $conf = (string) file_get_contents(dirname(__DIR__, 3) . '/.docker/apache/performance.conf');
        self::assertSame(1, preg_match('#QUERY_STRING\} =~ (/.+/)">#', $conf, $rule), 'The immutable rule of the Apache configuration.');
        $guest = $this->get('/products/teamspeak')->body();
        $this->actingAs($this->createUser());
        $panel = $this->get('/dashboard')->body();
        preg_match_all('#(?:href|src)="/assets/([^"]+)"#', $guest . $panel, $assets);
        self::assertNotEmpty($assets[1]);
        foreach ($assets[1] as $asset) {
            self::assertSame(1, preg_match($rule[1], (string) parse_url('/' . $asset, PHP_URL_QUERY)), $asset . ' carries a version the Apache rule caches as immutable.');
        }
        // The only synchronous script is the tiny shell boot script (sets the collapsed menu before the first paint, redesign 3.3).
        self::assertDoesNotMatchRegularExpression('#<script(?![^>]*\b(defer|async|type="module"|type="application/ld\+json")\b)(?![^>]*js/ui/boot\.js)[^>]*src=#', $guest . $panel, 'No render-blocking scripts.');
        self::assertLessThan(600, filesize(dirname(__DIR__, 3) . '/public/assets/js/ui/boot.js'), 'The boot script stays tiny.');
    }

    public function testCsrfTokensAreMaskedPerResponseAndAccepted(): void
    {
        $first = $this->get('/login')->body();
        $second = $this->get('/login')->body();
        preg_match('/name="_token" value="([a-f0-9]{128})"/', $first, $a);
        preg_match('/name="_token" value="([a-f0-9]{128})"/', $second, $b);
        self::assertNotSame($a[1] ?? '', $b[1] ?? '', 'A new mask per response.');
        $user = $this->createUser();
        $response = $this->post('/login', ['_token' => $b[1] ?? '', 'email' => $user->email, 'password' => 'Valid-Password-123']);
        self::assertTrue($response->isRedirect(), 'The masked token is accepted.');
        self::assertNotSame(419, $response->status());

        $this->cookies = [];
        $this->get('/login');
        $tampered = $this->post('/login', ['_token' => str_repeat('0', 64) . substr($b[1] ?? '', 64), 'email' => $user->email, 'password' => 'Valid-Password-123']);
        self::assertFalse($tampered->isRedirect() && $tampered->header('Location') === '/dashboard');
    }
}
