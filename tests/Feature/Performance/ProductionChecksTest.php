<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Performance;

use Nebrix\Auth\Role;
use Nebrix\Cache\CacheStore;
use Nebrix\Cache\NullCacheStore;
use Nebrix\Core\Config;
use Nebrix\Performance\ProductionChecks;
use Nebrix\Tests\FeatureTestCase;

/**
 * Production checks of the runtime (OPcache, template cache, class map,
 * cache driver, image formats): information outside production, warnings
 * in production – on Admin → Performance and as a notice on the admin
 * dashboard.
 */
final class ProductionChecksTest extends FeatureTestCase
{
    private function checks(string $env, ?CacheStore $store = null): ProductionChecks
    {
        $config = $this->app->container()->get(Config::class);

        return new ProductionChecks(new Config(['app' => ['env' => $env, 'debug' => false], 'paths' => ['cache' => $config->string('paths.cache')]]), $store ?? $this->app->container()->get(CacheStore::class));
    }

    public function testChecksAreInformationOutsideProductionAndWarningsInProduction(): void
    {
        $testing = $this->checks('testing')->run();
        $keys = array_column($testing, 'key');
        foreach (['opcache', 'twig', 'composer', 'cache', 'images'] as $key) {
            self::assertContains($key, $keys);
        }
        self::assertNotContains(ProductionChecks::WARNING, array_column($testing, 'status'), 'Never a warning outside production.');
        self::assertSame(0, $this->checks('testing')->warnings());

        $production = $this->checks('production', new NullCacheStore());
        $byKey = array_column($production->run(), null, 'key');
        self::assertSame(ProductionChecks::WARNING, $byKey['cache']['status'], 'CACHE_DRIVER=none is a warning in production.');
        // The test suite runs from a development install: Composer's class map is not authoritative.
        self::assertSame(ProductionChecks::WARNING, $byKey['composer']['status']);
        self::assertStringContainsString('--classmap-authoritative', $byKey['composer']['message']);
        self::assertSame(ProductionChecks::OK, $byKey['twig']['status']);
        // Optional extras stay notes.
        self::assertNotSame(ProductionChecks::WARNING, $byKey['images']['status']);
        self::assertGreaterThanOrEqual(2, $production->warnings());
    }

    public function testNoNoticeOutsideProduction(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringNotContainsString('The production checks found', $this->get('/admin')->body());
        self::assertStringContainsString('Not a production installation: problems are shown as information.', $this->get('/admin/performance')->body());
    }

    public function testWarningsAppearForStaffOnTheDashboardAndThePerformancePage(): void
    {
        $this->app->container()->instance(ProductionChecks::class, $this->checks('production', new NullCacheStore()));
        $this->actingAs($this->createUser(Role::ADMIN));
        $dashboard = $this->get('/admin')->body();
        self::assertStringContainsString('The production checks found settings that slow the panel down', $dashboard);
        $page = $this->get('/admin/performance')->body();
        self::assertStringContainsString('Production checks', $page);
        self::assertStringContainsString('APP_ENV=production: problems are warnings.', $page);
        self::assertStringContainsString('composer dump-autoload --no-dev --optimize --classmap-authoritative', $page);
    }
}
