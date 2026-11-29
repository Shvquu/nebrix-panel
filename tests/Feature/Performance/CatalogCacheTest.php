<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Performance;

use DateTimeImmutable;
use Nebrix\Billing\Sales\SaleService;
use Nebrix\Cache\CacheStore;
use Nebrix\Game\GameRepository;
use Nebrix\Repository\ProductRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\CountsQueries;
use Nebrix\Website\CatalogCache;

/**
 * Cache of the website catalog: served from the cache while nothing
 * changed, and never a stale public price – price, promotion, sale, stock,
 * game and tax changes are visible on the next page view, promotions and
 * sales start and end on the second (§ 11 PAngV previous price included).
 */
final class CatalogCacheTest extends FeatureTestCase
{
    use CountsQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-07-01 12:00:00'));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function product(int $price, array $extra = []): int
    {
        return $this->app->container()->get(ProductRepository::class)->create($extra + [
            'category' => 'teamspeak', 'name' => 'TS ' . random_int(1, 99999), 'slug' => 'ts-' . random_int(1, 999999), 'price' => $price, 'setup_fee' => 0, 'currency' => 'EUR',
            'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900, 'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'provisioning_config' => ['slots' => 32],
        ]);
    }

    /**
     * @return array<mixed>|null
     */
    private function entry(): ?array
    {
        return $this->app->container()->get(CacheStore::class)->get(CatalogCache::KEY);
    }

    private function at(string $moment): void
    {
        $this->clock()->freeze(new DateTimeImmutable($moment));
    }

    public function testRepeatedPageViewsAreServedFromTheCache(): void
    {
        $this->product(1000);
        self::assertStringContainsString('€11.90', $this->get('/products/teamspeak')->body());
        $entry = $this->entry();
        self::assertNotNull($entry, 'The first page view stores the catalog.');
        self::assertSame(strtotime('2026-07-01 12:05:00 UTC'), $entry['expires'], 'At most performance.catalog_cache_seconds (300).');

        [$response, $queries] = $this->recordQueries(fn () => $this->get('/products/teamspeak'));
        self::assertStringContainsString('€11.90', $response->body());
        self::assertSame([], array_values(array_filter($queries, static fn (string $q): bool => str_contains($q, 'FROM `nx_product_price_history` WHERE') || str_contains($q, 'FROM `nx_products` p WHERE'))), 'Nothing is rebuilt.');
        self::assertCount(1, array_filter($queries, static fn (string $q): bool => str_contains($q, 'CRC32')), 'One fingerprint query validates the entry.');
    }

    public function testPriceChangeIsShownOnTheNextPageView(): void
    {
        $id = $this->product(1000);
        self::assertStringContainsString('€11.90', $this->get('/products/teamspeak')->body());

        // Same second (frozen clock): the admin form …
        $this->app->container()->get(ProductRepository::class)->update($id, ['price' => 2000]);
        $body = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('€23.80', $body);
        self::assertStringNotContainsString('€11.90', $body);

        // … and a direct change without a new updated_at (imports, SQL).
        $this->db->run('UPDATE nx_products SET price = 1500 WHERE id = ?', [$id]);
        self::assertStringContainsString('€17.85', $this->get('/products/teamspeak')->body());
        $this->db->run('UPDATE nx_products SET tax_rate_bp = 700 WHERE id = ?', [$id]);
        self::assertStringContainsString('€16.05', $this->get('/products/teamspeak')->body(), '15.00 + 7 % VAT');
    }

    public function testPromotionStartsAndEndsOnTheSecond(): void
    {
        $this->product(1000, ['promo_bp' => 2500, 'promo_starts_at' => '2026-07-01 12:03:00', 'promo_ends_at' => '2026-07-01 12:06:00']);

        $before = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('€11.90', $before);
        self::assertStringNotContainsString('25 %', $before);
        self::assertSame(strtotime('2026-07-01 12:03:00 UTC'), $this->entry()['expires'] ?? null, 'The entry ends when the promotion starts.');

        $this->at('2026-07-01 12:02:59');
        self::assertStringNotContainsString('€8.93', $this->get('/products/teamspeak')->body());

        $this->at('2026-07-01 12:03:00');
        $running = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('€8.93', $running, '7.50 + 19 % VAT');
        self::assertMatchesRegularExpression('/instead of <s>€11\.90<\/s>/', $running, 'Previous lowest price (§ 11 PAngV).');
        self::assertSame(strtotime('2026-07-01 12:06:00 UTC'), $this->entry()['expires'] ?? null, 'The entry ends with the promotion.');

        $this->at('2026-07-01 12:06:00');
        $after = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('€11.90', $after);
        self::assertStringNotContainsString('€8.93', $after);
    }

    public function testSaleStartsAndEndsOnTheSecond(): void
    {
        $this->product(1000);
        $this->app->container()->get(SaleService::class)->save(null, [
            'name' => 'Flash sale', 'banner_text' => null, 'discount_bp' => 5000, 'permanent' => true, 'scope' => 'all', 'categories' => [], 'product_ids' => [],
            'starts_at' => '2026-07-01 12:01:00', 'ends_at' => '2026-07-01 12:02:00', 'show_banner' => true, 'is_active' => true,
        ], 1);

        self::assertStringNotContainsString('Flash sale', $this->get('/products/teamspeak')->body());
        self::assertSame(strtotime('2026-07-01 12:01:00 UTC'), $this->entry()['expires'] ?? null);

        $this->at('2026-07-01 12:01:30');
        $running = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('Flash sale', $running);
        self::assertStringContainsString('€5.95', $running);

        $this->at('2026-07-01 12:02:00');
        $after = $this->get('/products/teamspeak')->body();
        self::assertStringNotContainsString('Flash sale', $after);
        self::assertStringNotContainsString('€5.95', $after);

        // A sale stopped by staff (same second, direct change) ends at once.
        $this->db->run("UPDATE nx_sales SET ends_at = '2026-07-01 13:00:00'");
        self::assertStringContainsString('€5.95', $this->get('/products/teamspeak')->body());
        $this->db->run('UPDATE nx_sales SET is_active = 0');
        self::assertStringNotContainsString('€5.95', $this->get('/products/teamspeak')->body());
    }

    public function testLastUnitSoldShowsSoldOutAtOnce(): void
    {
        $id = $this->product(1000, ['stock' => 1]);
        self::assertStringNotContainsString('site-btn-disabled', $this->get('/products/teamspeak')->body());

        self::assertTrue($this->app->container()->get(ProductRepository::class)->reserveStock($id));
        self::assertStringContainsString('site-btn-disabled', $this->get('/products/teamspeak')->body(), 'Sold out on the next page view.');

        $this->app->container()->get(ProductRepository::class)->releaseStock($id);
        self::assertStringNotContainsString('site-btn-disabled', $this->get('/products/teamspeak')->body());
    }

    public function testDeactivatedGameAndHiddenProductDisappearAtOnce(): void
    {
        $games = $this->app->container()->get(GameRepository::class);
        $game = $games->save(null, ['slug' => 'valheim', 'name' => 'Valheim', 'is_active' => 1, 'sort_order' => 0, 'environment' => '{"ADMIN_LIST":"internal"}']);
        $id = $this->app->container()->get(ProductRepository::class)->create([
            'category' => 'minecraft', 'name' => 'Valheim 4 GB', 'slug' => 'valheim-4', 'price' => 799, 'setup_fee' => 0, 'currency' => 'EUR', 'billing_cycle' => 'monthly', 'tax_rate_bp' => 1900,
            'is_visible' => 1, 'is_active' => 1, 'auto_provision' => 0, 'game_id' => $game, 'provisioning_config' => ['memory_mb' => 4096, 'disk_mb' => 10240, 'cpu_percent' => 100],
        ]);
        self::assertSame(200, $this->get('/products/gameserver/valheim')->status());
        self::assertStringContainsString('Valheim', $this->get('/products/gameserver')->body());
        self::assertArrayNotHasKey('environment', $this->entry()['data']['games'][$game] ?? ['environment' => 1], 'Only the public fields of games are cached.');

        $this->db->run('UPDATE nx_games SET is_active = 0 WHERE id = ?', [$game]);
        self::assertSame(404, $this->get('/products/gameserver/valheim')->status());

        $this->db->run('UPDATE nx_games SET is_active = 1 WHERE id = ?', [$game]);
        self::assertSame(200, $this->get('/products/gameserver/valheim')->status());
        $this->db->run('UPDATE nx_products SET is_visible = 0 WHERE id = ?', [$id]);
        self::assertSame(404, $this->get('/products/gameserver/valheim')->status(), 'No public product left.');
    }

    public function testTaxSettingChangesThePricesAtOnce(): void
    {
        $this->product(1000);
        self::assertStringContainsString('€11.90', $this->get('/products/teamspeak')->body());
        $this->app->container()->get(SettingsRepository::class)->set('tax.small_business', true);
        $body = $this->get('/products/teamspeak')->body();
        self::assertStringContainsString('€10.00', $body);
        self::assertStringNotContainsString('€11.90', $body);
    }

    public function testCacheCanBeSwitchedOff(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('performance.catalog_cache_seconds', 0);
        $id = $this->product(1000);
        self::assertStringContainsString('€11.90', $this->get('/products/teamspeak')->body());
        self::assertNull($this->entry());
        $this->db->run('UPDATE nx_products SET price = 2000 WHERE id = ?', [$id]);
        self::assertStringContainsString('€23.80', $this->get('/products/teamspeak')->body());
    }

    public function testBatchedPreviousPricesEqualThePerProductQuery(): void
    {
        $products = $this->app->container()->get(ProductRepository::class);
        $this->at('2026-04-01 00:00:00');
        $id = $this->product(1000, ['billing_cycles' => ['quarterly' => 500, 'annually' => 1000]]);
        foreach (['2026-04-20 10:00:00' => 900, '2026-05-02 00:00:00' => 1100, '2026-05-02 00:00:00 ' => 700, '2026-05-30 23:59:59' => 1200, '2026-06-15 00:00:00' => 1000] as $moment => $price) {
            $this->at(trim($moment));
            $products->update($id, ['price' => $price]);
        }
        $this->at('2026-06-20 00:00:00');
        $products->update($id, ['billing_cycles' => ['quarterly' => 1000, 'annually' => 2000]]);

        $history = $products->priceHistories([$id])[$id];
        foreach (['2026-04-01 00:00:00', '2026-04-20 09:59:59', '2026-04-20 10:00:00', '2026-05-02 00:00:00', '2026-05-20 12:00:00', '2026-05-31 00:00:00', '2026-06-01 00:00:00', '2026-06-29 23:59:59', '2026-07-01 00:00:00', '2026-08-01 00:00:00', '2025-01-01 00:00:00'] as $moment) {
            foreach ([null, 'quarterly', 'annually'] as $cycle) {
                self::assertSame(
                    $products->lowestPriceBefore($id, $moment, 30, $cycle),
                    ProductRepository::lowestInHistory($history[$cycle ?? ''] ?? [], $moment),
                    sprintf('%s / %s', $moment, $cycle ?? 'own cycle'),
                );
            }
        }
    }
}
