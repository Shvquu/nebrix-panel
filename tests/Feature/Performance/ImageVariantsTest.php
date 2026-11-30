<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Performance;

use Nebrix\Core\Config;
use Nebrix\Game\GameImageStore;
use Nebrix\Game\GameRepository;
use Nebrix\Marketing\ImageVariantBackfill;
use Nebrix\Marketing\ImageVariants;
use Nebrix\Marketing\MediaStore;
use Nebrix\Repository\ProductRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\MarketingTestHelpers;
use Nebrix\Tests\Support\TemporaryFiles;

/**
 * Responsive images: AVIF/WebP variants in 480/960/1600 px on upload and by
 * the scheduler, <picture> with srcset and explicit size in the templates,
 * long-lived immutable caching of the variants with the visibility rules
 * of the originals. Without GD (or without AVIF/WebP) only the size of the
 * original is recorded and the original is shown – the variant tests are
 * skipped there.
 */
final class ImageVariantsTest extends FeatureTestCase
{
    use MarketingTestHelpers;

    private string $gameDir = '';

    private string $mediaDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->gameDir = sys_get_temp_dir() . '/nebrix-variants-games-' . bin2hex(random_bytes(4));
        $this->mediaDir = sys_get_temp_dir() . '/nebrix-variants-media-' . bin2hex(random_bytes(4));
        [$games, $media] = [$this->gameDir, $this->mediaDir];
        $this->app->container()->set(GameImageStore::class, static fn ($c): GameImageStore => new GameImageStore($c->get(Config::class), $games, false));
        $this->app->container()->set(MediaStore::class, static fn ($c): MediaStore => new MediaStore($c->get(Config::class), $media, false));
    }

    protected function tearDown(): void
    {
        TemporaryFiles::remove($this->gameDir);
        TemporaryFiles::remove($this->mediaDir);
        parent::tearDown();
    }

    /** A valid RGB PNG of the given size, written without GD (the 8.4 test image has none). */
    private static function pngOfSize(int $width, int $height): string
    {
        $row = "\0" . str_repeat("\x30\x90\xd0", $width);
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)) . $chunk('IDAT', (string) gzcompress(str_repeat($row, $height), 9)) . $chunk('IEND', '');
    }

    private function upload(MediaStore $store, int $width, int $height): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, self::pngOfSize($width, $height));

        return $store->store(['tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'name' => 'cover.png', 'size' => filesize($path)]);
    }

    /**
     * @return array{0: string, 1: int} image name and game ID
     */
    private function gameWithImage(int $width = 1800, int $height = 900): array
    {
        $name = $this->upload($this->app->container()->get(GameImageStore::class), $width, $height);
        $game = $this->app->container()->get(GameRepository::class)->save(null, ['slug' => 'rust', 'name' => 'Rust', 'is_active' => 1, 'sort_order' => 0, 'image' => $name]);
        $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'minecraft', 'name' => 'Rust 8 GB', 'slug' => 'rust-8', 'price' => 999, 'setup_fee' => 0, 'currency' => 'EUR', 'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900,
            'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'game_id' => $game, 'provisioning_config' => ['memory_mb' => 8192, 'disk_mb' => 20480, 'cpu_percent' => 200],
        ]);

        return [$name, $game];
    }

    private function requireVariantSupport(): void
    {
        if (ImageVariants::formats() === []) {
            self::markTestSkipped('This PHP build cannot write AVIF or WebP (no GD or GD without these formats).');
        }
    }

    public function testUploadRecordsTheSizeAndCreatesVariantsWhenSupported(): void
    {
        [$name] = $this->gameWithImage(1800, 900);
        $manifest = $this->app->container()->get(GameImageStore::class)->variants()->manifest($name);
        self::assertNotNull($manifest);
        self::assertSame([1800, 900], [$manifest['width'], $manifest['height']]);
        self::assertSame(ImageVariants::formats(), $manifest['formats']);
        if (ImageVariants::formats() === []) {
            self::assertSame([], $manifest['sources'], 'Without GD support the original is used.');

            return;
        }
        foreach (ImageVariants::formats() as $format) {
            self::assertSame([480, 960, 1600], array_column($manifest['sources'][$format], 'width'));
            foreach ($manifest['sources'][$format] as $source) {
                self::assertMatchesRegularExpression(ImageVariants::NAME_PATTERN, $source['file']);
                self::assertStringStartsWith(substr($name, 0, 32) . '.' . $source['width'] . '.', $source['file']);
                $info = getimagesize($this->gameDir . '/variants/' . $source['file']);
                self::assertSame([$source['width'], (int) round(900 * $source['width'] / 1800)], [$info[0] ?? 0, $info[1] ?? 0]);
            }
        }
        // Small images: one variant in their own width, never enlarged.
        $small = $this->upload($this->app->container()->get(MediaStore::class), 400, 300);
        $manifest = $this->app->container()->get(MediaStore::class)->variants()->manifest($small);
        self::assertSame([400], array_column($manifest['sources'][ImageVariants::formats()[0]] ?? [], 'width'));
    }

    public function testPicturesHaveSrcsetSizeAndLazyLoading(): void
    {
        [$name] = $this->gameWithImage();
        $picker = $this->get('/products/gameserver')->body();
        self::assertStringContainsString('<img src="/media/games/' . $name . '" alt="" width="1800" height="900" loading="lazy" decoding="async">', $picker);
        $hero = $this->get('/products/gameserver/rust')->body();
        self::assertStringContainsString('<img src="/media/games/' . $name . '" alt="Rust" width="1800" height="900" fetchpriority="high">', $hero, 'Above the fold: no lazy loading.');
        if (ImageVariants::formats() === []) {
            self::assertStringNotContainsString('<source', $picker);

            return;
        }
        foreach (ImageVariants::formats() as $format) {
            self::assertMatchesRegularExpression('#<source type="image/' . $format . '" srcset="/media/games/v/[a-f0-9]{32}\.480\.[a-f0-9]{10}\.' . $format . ' 480w, /media/games/v/\S+ 960w, /media/games/v/\S+ 1600w" sizes="\(min-width: 1180px\) 270px, \(min-width: 600px\) 50vw, 100vw">#', $picker);
        }
        if (in_array('avif', ImageVariants::formats(), true)) {
            self::assertLessThan(strpos($picker, 'image/webp') ?: PHP_INT_MAX, strpos($picker, 'image/avif'), 'AVIF first.');
        }
    }

    public function testVariantsAreCachedImmutableAndFollowTheVisibilityOfTheOriginal(): void
    {
        $this->requireVariantSupport();
        [$name, $game] = $this->gameWithImage();
        $format = ImageVariants::formats()[0];
        $variant = $this->app->container()->get(GameImageStore::class)->variants()->manifest($name)['sources'][$format][0]['file'] ?? '';

        $response = $this->get('/media/games/v/' . $variant);
        self::assertSame(200, $response->status());
        self::assertSame(ImageVariants::MIME[$format], $response->header('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $response->header('Cache-Control'));
        self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->header('Content-Security-Policy'));
        $etag = (string) $response->header('ETag');
        $this->serverOverrides = ['HTTP_IF_NONE_MATCH' => $etag];
        $again = $this->get('/media/games/v/' . $variant);
        self::assertSame([304, ''], [$again->status(), $again->body()]);
        self::assertSame($etag, $again->header('ETag'));
        $this->serverOverrides = [];

        $this->db->update('nx_games', ['is_active' => 0], ['id' => $game]);
        self::assertSame(404, $this->get('/media/games/v/' . $variant)->status(), 'Inactive game: not public.');
        $this->actingAs($this->staffWith(['products.view']));
        $staff = $this->get('/media/games/v/' . $variant);
        self::assertSame([200, 'private, no-store'], [$staff->status(), $staff->header('Cache-Control')]);
        self::assertSame(404, $this->get('/media/games/v/' . str_repeat('a', 32) . '.480.0123456789.' . $format)->status());
        self::assertSame(404, $this->get('/media/v/' . $variant)->status(), 'A game cover is no marketing image.');

        // Marketing images: public as the preview image for social networks only.
        $image = $this->upload($this->app->container()->get(MediaStore::class), 1200, 630);
        $marketing = $this->app->container()->get(MediaStore::class)->variants()->manifest($image)['sources'][$format][0]['file'] ?? '';
        $this->cookies = [];
        self::assertSame(404, $this->get('/media/v/' . $marketing)->status());
        $this->app->container()->get(SettingsRepository::class)->set('seo.og_image', $image);
        self::assertSame(200, $this->get('/media/v/' . $marketing)->status());
    }

    public function testSchedulerCreatesMissingVariantsAndDeletionRemovesThem(): void
    {
        [$name] = $this->gameWithImage(1000, 500);
        $store = $this->app->container()->get(GameImageStore::class);
        $store->variants()->delete($name);
        self::assertNull($store->variants()->manifest($name));
        self::assertTrue($store->variants()->outdated($name));

        self::assertSame(1, $this->app->container()->get(ImageVariantBackfill::class)->run());
        self::assertFalse($store->variants()->outdated($name));
        self::assertSame(0, $this->app->container()->get(ImageVariantBackfill::class)->run(), 'Nothing left to do.');
        $files = glob($this->gameDir . '/variants/' . substr($name, 0, 32) . '.*') ?: [];
        self::assertCount(1 + 3 * count(ImageVariants::formats()), $files, 'Manifest plus 480, 960 and 1000 px per format.');

        $store->delete($name);
        self::assertSame([], glob($this->gameDir . '/variants/' . substr($name, 0, 32) . '.*') ?: []);
    }

    /**
     * Images narrower than 10 px (e.g. a 1×1 test PNG) get a variant in their
     * own width ("<base>.1.<hash>.webp"): it has to be listed, served and
     * deleted like any other, not left behind as an orphan file.
     */
    public function testTinyImagesLeaveNoOrphanVariantsAfterDeletion(): void
    {
        [$name] = $this->gameWithImage(1, 1);
        $store = $this->app->container()->get(GameImageStore::class);
        $base = substr($name, 0, 32);
        self::assertCount(1 + count(ImageVariants::formats()), glob($this->gameDir . '/variants/' . $base . '.*') ?: [], 'Manifest plus one 1 px variant per format.');
        $manifest = $store->variants()->manifest($name);
        self::assertNotNull($manifest);
        self::assertSame([1, 1], [$manifest['width'], $manifest['height']]);
        foreach (ImageVariants::formats() as $format) {
            self::assertSame([1], array_column($manifest['sources'][$format] ?? [], 'width'), 'Every variant written is listed in the manifest.');
            $variant = $manifest['sources'][$format][0]['file'] ?? '';
            self::assertSame($base, ImageVariants::originalBase($variant));
            self::assertSame(200, $this->get('/media/games/v/' . $variant)->status());
        }
        // Still strict: only widths write() can produce.
        foreach (['0', '01', '0480', '12345', ''] as $width) {
            self::assertNull(ImageVariants::originalBase($base . '.' . $width . '.0123456789.webp'), 'Width "' . $width . '"');
        }

        $store->delete($name);
        self::assertSame([], glob($this->gameDir . '/variants/*') ?: [], 'No orphan variant after deletion.');
    }
}
