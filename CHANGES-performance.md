# Changes: performance

## User-visible changes

* Website pages (start page, product pages, game pages, domains, sitemap, landing pages, blog layout) are served from a validated catalog cache: 92 → 3 SQL statements and about 4× less server time per page. Prices, stock, promotions, sales and games are never stale (fingerprint per request, expiry at every promotion/sale boundary).
* Responsive images: uploaded marketing images and game covers get AVIF/WebP variants (480/960/1600 px) on upload and by the scheduler; the website, the blog and the shop show them with `<picture>`/`srcset`, explicit width/height and lazy loading below the fold. Variants are served immutable for a year under content-hashed names.
* Compression and caching: the Docker image compresses text responses with Brotli (gzip as fallback), caches versioned assets and branding uploads for a year as immutable, answers repeat views of public website pages by guests, sitemap, feed, brand stylesheet and public images with 304 (ETag). Signed-in users' pages stay `no-store`. CSRF tokens are masked per response (BREACH). Public images are cached for a year (random names).
* Web Vitals of real visitors: `rum.js` measures LCP, CLS, INP (FID fallback) and TTFB of 10 % of the page views (signed-in users; the public website only when switched on) and sends them without cookies or identifiers; daily histograms per page type; Admin → Performance shows p75, good share and trend per metric and page type, and the catalog cache state.
* Production checks: Admin → Performance lists OPcache (on, timestamp checks off, memory, file slots), template cache, authoritative class map, cache driver, image formats and compression; in production failures are warnings and the admin dashboard shows a notice. The Docker PHP configuration adds `opcache.interned_strings_buffer` and a larger realpath cache.
* Customer shop: 55 → 8 statements (running sales read once per page). Admin dashboard: 26 → 20 statements, revenue from a covering index. Admin service list: the total no longer joins every service.

## Migrations, tables, columns

* `2026_11_30_000130_create_public_cache`: table `nx_public_cache` (`cache_key` CHAR(64) PK, `payload` MEDIUMBLOB, `expires_at`) – database driver of the public-data cache.
* `2026_11_30_000131_add_performance_indexes`: index `idx_nx_transactions_revenue` (`status`, `currency`, `created_at`, `gateway`, `type`, `amount`) on `nx_transactions`.
* `2026_11_30_000132_create_web_vitals`: table `nx_web_vitals` (`day`, `page`, `metric`, `bucket`, `samples`; PK over the first four) – aggregates only.

## Settings

* `performance.catalog_cache_seconds` (group `performance`, Admin → Settings → System → Performance), default 300, 0 = off.
* `performance.rum_enabled` (default on), `performance.rum_website` (default off), `performance.rum_sample_percent` (default 10).
* `.env`: `CACHE_DRIVER` = `auto` (default) | `apcu` | `redis` | `database` | `none`.

## Permissions, routes, scheduler tasks, mail templates

* Routes (`config/routes/performance.php`): `GET /media/v/{variant}`, `GET /media/games/v/{variant}` (same visibility as the originals); `POST /rum` (CSRF-exempt beacon endpoint: origin check, rate limits, validation); `GET /admin/performance` and `POST /admin/performance/cache/clear` (permission `settings.system`, existing).
* Scheduler tasks (`Nebrix\Performance\PerformanceTasks`, one line in `Scheduler`): `media.variants` (every 15 minutes, 20 images per run), `performance.cleanup` (daily: Web Vitals older than 400 days, expired `nx_public_cache` rows).
* Admin navigation: "Performance" under Configuration (`layouts/admin.twig`, one line).
* No new permissions or mail templates.

## Shared files touched

* `config/app.php` (`cache.driver`), `config/container.php` (binding of `Nebrix\Cache\CacheStore`), `.env.example` (`CACHE_DRIVER`), `src/Controller/Admin/SettingsController.php` (group "Performance" on the System page).
* `src/Database/Connection.php`: `listen()` for query counting (no effect unless a listener is set).
* `src/Website/WebsiteCatalog.php`, `src/Repository/ProductRepository.php` (`priceHistories()`, `lowestInHistory()`), `src/Billing/Sales/SaleService.php` (`nextChange()`), `src/Billing/OrderService.php` (`previewing()`), `src/Controller/Customer/StoreController.php`, `src/Controller/Api/StoreController.php`, `src/Admin/DashboardStats.php`, `src/Repository/UserRepository.php` (`recentCustomers()`), `src/Service/ServiceRepository.php` (count of `paginate()`).
* Production checks: `src/Admin/DashboardStats.php` (notice when a check fails in production; new constructor dependency `ProductionChecks`), `.docker/php/nebrix.ini` (interned strings buffer, realpath cache).
* Caching/compression: `src/Http/HttpKernel.php` (one line: `PublicCache::apply()`), `src/Security/Csrf.php` (`masked()`, masked tokens accepted), `src/View/View.php` (`csrfToken()` masked), `src/Controller/Marketing/SeoController.php` and `src/Controller/GameImageController.php` (public images: `max-age=31536000, immutable`), `resources/views/layouts/base.twig` and `layouts/website.twig` (one include line each: `partials/performance_head.twig`), `.docker/Dockerfile` (`a2enmod brotli deflate filter`, `a2enconf performance`, Debian's deflate.conf emptied), new `.docker/apache/performance.conf`. Tests adjusted: `tests/Feature/AuthenticationTest.php` (masked token has 128 hex characters), `tests/Feature/BlogTest.php` (immutable image caching).
* Images: `src/Marketing/MediaStore.php` (variants on upload, deleted with the image), `src/Game/GameImageStore.php` (logger), `src/View/View.php` (`withExtension()`), templates `website/_game_picker.twig`, `website/game.twig`, `website/_post_card.twig`, `website/blog/show.twig`, `customer/store/index.twig`, `admin/games/index.twig` (attributes only), `public/assets/css/games.css` (one rule), `src/Scheduler/Scheduler.php` (constructor parameter + `...$this->performance->tasks()`), `.docker/Dockerfile` (GD with WebP/AVIF/JPEG/FreeType).
* Tests of other areas adjusted to the `variants/` subdirectory of the image stores: `tests/Unit/Marketing/MarketingHelpersTest.php`, `tests/Support/MarketingTestHelpers.php`, `tests/Feature/GameCatalogTest.php`, `tests/Feature/MarketingSeoTest.php` (registers the new Twig extension in its own View).

## Tested only against fakes / not tested

* The Redis driver of the cache (`RedisCacheStore`) is not covered by tests (no Redis in the test environment); the APCu driver is not tested (APCu is not installed for the CLI). The database driver is used by the tests.
* Variant generation runs in the tests where GD can write AVIF/WebP (PHP 8.3 locally: WebP; the production image: AVIF + WebP, checked once by running ImageVariantsTest in a build of the new image); the PHP 8.4 test image has no GD, there the size-only fallback is tested and the serving test is skipped.
* The Apache configuration (Brotli preferred over gzip, immutable assets, 304 through compression) was checked manually in a container of the PHP 8.4 Apache image with the new configuration and GD build against the demo database; it is not part of the automated suite (a test checks that every asset URL matches the immutable rule of `performance.conf`).
* The production checks were run in a container of the PHP 8.4 Apache image with the new GD build and configuration (all passed except the class map, because that container used the development `vendor/`); the Composer build stage of the Dockerfile could not be run here (no network for Composer), so the authoritative class map of the real image is unverified by a build.
* APCu is not added to the image (documented as optional): PECL downloads were not possible in the test environment, so an image with APCu could not be verified.
* `rum.js` was checked end-to-end in headless Chromium against the demo (beacons recorded; HeadlessChrome itself is ignored as a bot, so the check used a regular user agent).

## Limitations

* The fingerprint is a CRC32-based checksum (count, XOR and sum per table): an accidental collision after a change is theoretically possible (two independent 32-bit sums must both match); the entry then still ends after `performance.catalog_cache_seconds`.
* The consistency of the fingerprint and the cached data relies on InnoDB's default isolation level REPEATABLE READ.
* Public originals and variants may stay in browser and proxy caches after a post is unpublished or a game deactivated (they were public before); the server answers 404 from then on.
* RUM p75 values are interpolated within value ranges (about 10–25 % wide); INP is approximated like the web-vitals library (98th percentile of the page's interactions, one beacon per page view when it is first hidden – interactions after the visitor returns to the tab are not counted).
* Browsers without `PerformanceObserver.supportedEntryTypes` or `sendBeacon` are not measured; browsers that lack an entry type (e.g. layout shifts or event timing) send fewer metrics.
