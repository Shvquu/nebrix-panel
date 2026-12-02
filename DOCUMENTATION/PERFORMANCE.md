# Performance

How Nebrix keeps the public website, the customer area and the administration fast, what is cached (and why that never shows a wrong price), and how to measure it.

## Catalog cache (website products and prices)

Every page of the public website needs the whole catalog: the navigation lists all product pages with their "from" price, and the product pages show packages, billing cycles, promotions, sales and – for promotions – the previous lowest price of the last 30 days (§ 11 PAngV). This used to be calculated on every page view with one or two queries per promoted product and billing cycle (92 statements per page in the demo data set).

`Nebrix\Website\CatalogCache` now prepares the catalog once and reuses it:

| What | How |
|---|---|
| Stored data | Prepared products (prices incl. VAT, promotions, previous prices, cycles, specs), active games (public fields only) and running sales. Never orders, customer data or secrets. |
| Validation | Every page view computes a **fingerprint** with one aggregate query (≈ 0.3 ms): a CRC checksum over every catalog column of `nx_products` (price, stock, promotion dates, visibility, game, texts, …), `nx_games`, `nx_sales` and the size of `nx_product_price_history`, plus the settings that change prices (`tax.small_business`, `orders.first_period_discount_cap_months`) and the code version. A different fingerprint means the entry is rebuilt. This catches every write path – admin forms, the last unit of stock sold by an order, TLD imports, direct SQL – without any invalidation call that could be forgotten. |
| Time boundaries | An entry expires at the next moment a promotion or a sale starts or ends, or a recorded price enters or leaves the 30-day window of a previous price (promotions without a start date), and after `performance.catalog_cache_seconds` (default 300 s) at the latest: TTL ≤ time to the next boundary. |
| Consistency | The entry is built inside a read transaction whose first statement is the fingerprint, so data and fingerprint come from the same snapshot (InnoDB REPEATABLE READ). |
| Orders | The order flow (`OrderService`: quote on the order page, cart, order, invoice, renewal) always calculates live. The website only displays. |
| Storage | `CACHE_DRIVER` in `.env`: `auto` (default: APCu when the extension is enabled, otherwise the database table `nx_public_cache`), `apcu`, `redis` (`REDIS_URL`), `database`, `none`. Entries are serialized arrays (objects are never restored), compressed for database/Redis (≈ 11 KB for 68 products). |
| Switch off | Admin → Settings → System → Performance: `0` seconds. |

The previous lowest price is now taken from one query for the price history of all promoted products (`ProductRepository::priceHistories()` + `lowestInHistory()`); a test checks that it equals the per-product SQL (`lowestPriceBefore()`, still used by the admin form) for every cycle and many moments.

### Other N+1 queries and indexes

| Page | Before | Change |
|---|---|---|
| Website (every page) | 92 statements | Catalog cache; 3 statements when cached, 10 when rebuilt – independent of the number of products. |
| Customer shop `/store` | 55 statements (running sales read once per product) | `OrderService::previewing()` reads the running sales and the customer group once for all prices of the page (also the REST API product list). Orders never run inside it. 8 statements. |
| Admin dashboard | 26 statements, two full scans of `nx_transactions`, customers sorted completely for the "newest customers" box | Revenue (month + total) in one pass over the new covering index `idx_nx_transactions_revenue`; customers per status in one `GROUP BY`; job counts and failed services read once; newest customers read along `idx_nx_users_created_at` (7 rows instead of a filesort of all accounts). 20 statements. |
| Admin service list | The total joined users, products and integrations for every service | Counts `nx_services` alone unless the search needs the e-mail address (every service has a user – foreign key). 28 → 9 ms with 20,000 services. |
| Customer dashboard, service list | 10 / 5 statements | No N+1 found; the query-count tests keep it that way. |

`tests/Feature/Performance/QueryCountTest.php` fails when one of these pages runs more statements for more products, services or invoices (N+1) or exceeds its budget. The helper `Nebrix\Tests\Support\CountsQueries` counts statements through `Connection::listen()` (a no-op unless a listener is set).

## Responsive images

Uploaded marketing images (blog covers, preview image for social networks) and game covers get resized variants:

| What | How |
|---|---|
| Sizes | 480, 960 and 1600 px wide – only below the original's width, plus one variant in the original width (max. 1600 px); never enlarged. |
| Formats | AVIF (quality 52, speed 8) and WebP (quality 80) – whatever the GD build of the server can write, detected at runtime (`ImageVariants::formats()`). Without GD, or GD without both formats, only the size of the original is recorded and the original is shown. |
| When | On upload (≈ 0.3 s for six variants of a 1600×900 image in the Docker image) and by the scheduler task `media.variants` (every 15 minutes, 20 images per run) for images uploaded earlier or before the server could write AVIF/WebP. Never while a page renders. A failure is logged; the upload and the original are kept. |
| Storage | `storage/uploads/marketing/variants/` and `storage/uploads/games/variants/` (outside the document root), named `<original>.<width>.<content hash>.<avif\|webp>`, plus a manifest `<original>.json` (size of the original, variants). Deleting an image deletes its variants. |
| Delivery | `/media/v/{name}` and `/media/games/v/{name}` with the visibility rules of the originals (public preview image / cover of a public post / image of an active game; otherwise only staff with `content.view` / `products.view`), as attachment with `nosniff` and a sandbox policy. Public variants: `Cache-Control: public, max-age=31536000, immutable` and an `ETag` (304 on `If-None-Match`); a new encoding gets a new name. |
| Markup | Twig function `picture('media'\|'games', name, {alt, sizes, class, eager})`: `<picture>` with an AVIF and a WebP `<source>` (`srcset` with `w` descriptors, `sizes` per place), the original as `<img>` fallback with the original's `width`/`height` (no layout shift), `loading="lazy" decoding="async"` below the fold, `fetchpriority="high"` for the image above the fold (game page hero, blog post cover, game header in the shop). `picture { display: contents; }` keeps the layout of the existing CSS. Used on the game picker, game pages, blog list and post, and the game cards of the shop. |

Run the scheduler as the web server user (as the Docker image does): variants are written with the permissions of the originals (`0640`, directory `0750`); files the web server cannot read are ignored and the original is shown.

Demo game covers (six 640×360 PNGs): 83 KB as PNG, 14 KB as WebP in 480 px (what a desktop browser loads for the 270 px wide cards; AVIF is smaller still). A 1600×900 photo: JPEG 73 KB → AVIF 33 KB / WebP 25 KB at 1600 px, 5–6 KB at 480 px.

The production image (`.docker/Dockerfile`) builds GD with JPEG, WebP, AVIF (libavif) and FreeType and fails the build if `imagewebp()`/`imageavif()` are missing; the build-only `-dev` packages are removed again (+33 MB for the runtime libraries).

## Compression and browser caching

### What the Docker image does (`.docker/apache/performance.conf`)

| Response | Compression | Cache-Control | Validators |
|---|---|---|---|
| Versioned assets `/assets/…?v=<hash>` (every `asset()` URL; the hash changes with the file) | Brotli (quality 5), gzip for clients without Brotli | `public, max-age=31536000, immutable` | Last-Modified (Apache) |
| Assets without version (modules imported by noVNC) | same | `public, max-age=3600` | Last-Modified |
| Logo/favicon `/uploads/branding/(logo\|favicon)-<random>.…` | – | `public, max-age=31536000, immutable` | Last-Modified |
| Public website pages for **guests** (start page, products, game pages, about, landing pages, blog, status page) | Brotli/gzip | `private, no-cache`, `Vary: Cookie` | `ETag` → `304 Not Modified` with an empty body |
| Sitemap, robots.txt, blog feed, brand stylesheet, status JSON | Brotli/gzip | as before (`public, max-age=…`) | `ETag` → 304 |
| Public images and their variants (random or content-hashed names) | – | `public, max-age=31536000, immutable` (was one day) | `ETag` → 304 |
| Everything else, and **every page of a signed-in user** | Brotli/gzip | `no-store, private` (unchanged) | none |

* `Nebrix\Http\PublicCache` (applied by the kernel) decides from an explicit list of controller actions; a guest page that sets a cookie (e.g. a form that starts a session) is not marked cacheable. The ETag is the xxh128 hash of the body, so a changed price, flash message or sale banner always gives a new tag. `Nebrix\Http\HttpCache` also accepts the `-gzip`/`-br` suffixes Apache adds to ETags of compressed responses and weak tags (`W/`).
* Debian's default `deflate.conf` is emptied in the image: it would gzip HTML/CSS/JS before Brotli gets a chance. Images and fonts are never compressed again.
* **BREACH**: compressed pages that reflect input and contain a secret can leak the secret. Pages now carry the CSRF token only XOR-masked with a fresh random pad per response (`Csrf::masked()`, 128 hex characters); `Csrf::validate()` accepts masked and plain tokens (API clients, tests).
* Render-blocking resources: every script is `defer`, `async` or a module (checked by `HttpCachingTest`); the stylesheets are versioned and cached immutable, so repeat views load them from the cache.
* Fonts: Nebrix ships **Inter** as a single variable WOFF2 (`public/assets/fonts/critical/InterVariable.woff2`, 344 KB, weights 100–900, SIL OFL 1.1 – see `THIRD_PARTY_NOTICES.md`). The layouts preload it (`partials/performance_head.twig` lists every `public/assets/fonts/critical/*.woff2`, versioned) and `ui.css` declares it with `font-display: swap`, so text renders immediately in the system fallback (`"Segoe UI", system-ui, …`) and switches to Inter once the file is cached. The website keeps its own stack (`"Nunito", …`, no download). To add further self-hosted fonts put the WOFF2 files needed above the fold into the same directory. The Docker configuration serves `.woff2` as `font/woff2` with the immutable rule.

Transferred bytes through the Docker Apache configuration (demo data, guests):

| Resource | Uncompressed | gzip (Debian default before: HTML, CSS, JS only) | Brotli (now) |
|---|---|---|---|
| `/` | 46,140 | 8,482 | 7,716 |
| `/products/vserver` | 72,951 | 6,008 | 5,145 |
| `/products/gameserver` | 22,275 | 4,155 | 3,906 |
| `/products/gameserver/minecraft` | 43,492 | 5,968 | 5,541 |
| `/products/domains` | 28,754 | 4,502 | 4,153 |
| `website.css` | 34,459 | 7,188 | 6,895 |
| `website.js` | 17,016 | 4,665 | 4,419 |
| `app.css` | 39,019 | 7,876 | 7,609 |
| Repeat view of a product page (guest) | | | 304, 0 bytes body; assets from the cache without a request |

Before, versioned assets had no `Cache-Control` at all (browsers guessed a lifetime and revalidated), and every page view of a guest transferred the full page.

### nginx equivalents

When nginx serves `public/` and passes PHP to PHP-FPM:

```nginx
# Compression (ngx_brotli is a separate module; gzip is built in)
brotli on;                 # if the brotli module is installed
brotli_comp_level 5;
brotli_types text/plain text/css text/xml text/javascript application/javascript application/json application/xml application/atom+xml application/rss+xml application/manifest+json image/svg+xml;
gzip on;
gzip_comp_level 6;
gzip_vary on;
gzip_proxied any;
gzip_types text/plain text/css text/xml text/javascript application/javascript application/json application/xml application/atom+xml application/rss+xml application/manifest+json image/svg+xml;

# Versioned assets: one year, immutable; others one hour (map in the http block)
map $arg_v $nebrix_asset_cache {
    "~^[0-9a-f]{8}$" "public, max-age=31536000, immutable";
    default          "public, max-age=3600";
}
location /assets/ {
    add_header Cache-Control $nebrix_asset_cache always;
    try_files $uri =404;
}
location ~ ^/uploads/branding/(logo|favicon)-[a-f0-9]{16}\.(png|jpg|webp|ico)$ {
    add_header Cache-Control "public, max-age=31536000, immutable" always;
}
types { font/woff2 woff2; }
```

nginx passes the `ETag` set by PHP through unchanged when it compresses (it turns strong tags into weak ones, `W/"…"`, which Nebrix accepts). Do not add `etag off` for PHP locations, and never add caching headers to `location ~ \.php$` – the application decides per response.

## Web Vitals of real visitors (RUM)

Lab numbers (above) say how fast the server is; real-user measurements say how fast pages feel on customers' devices and networks.

| Part | What it does |
|---|---|
| `public/assets/js/rum.js` | 2 KB (≈ 1 KB with Brotli), no library, loaded with `defer`. For a sample of page views (`performance.rum_sample_percent`, default 10 %, decided in the browser) it observes **LCP**, **CLS** (largest session window), **INP** (98th percentile of the interactions; **FID** in browsers without INP) and **TTFB** with `PerformanceObserver` and sends them once with `navigator.sendBeacon` when the page is hidden. Automated browsers (`navigator.webdriver`) do not measure. |
| What is sent | `{"p": "/services/{id}", "lcp": 1830, "cls": 40, "inp": 120, "ttfb": 210}` – the page type is the **route pattern** (never the URL with IDs or query), values in ms (CLS × 1000). |
| `POST /rum` | Without CSRF token (beacons cannot send one; nothing of a user changes), but: an `Origin` header is **required** and must match this installation – scheme, host and port of `APP_URL` or of the address the request was sent to (browsers send `Origin` with every POST, also with same-origin beacons; a missing, `null` or foreign origin → 403), body ≤ 1 KB, only known metrics as non-negative integers (anything else → 400), the page type must be a GET route that is measured (other names are dropped), page types of the administration (`/admin…`) count only from staff sessions (from customers and visitors they are dropped), bots/crawlers/monitoring/headless browsers (user agent) are ignored, values above 120 s are dropped, 60 beacons per client (IPv4 address / IPv6 /64) and 10 minutes plus 3,000 per minute in total (→ 429). Answers 204 with no cookie. |
| Storage | `nx_web_vitals`: per day, page type and metric only the **number of measurements per value range** (27 ranges for times, 17 for CLS, with the "good"/"poor" thresholds as range bounds). Single measurements are never stored. Histograms older than 400 days are removed daily (`performance.cleanup`). |
| Admin → Performance | Permission `settings.system`. p75 per metric (interpolated within its range), share of good values, number of measurements and a daily p75 trend line for the last 7/28/90 days; table per page type with good / needs improvement / poor ratings (thresholds of Google's Core Web Vitals: LCP 2.5/4 s, INP 200/500 ms, CLS 0.1/0.25, TTFB 0.8/1.8 s, FID 100/300 ms). Also the state of the catalog cache with a "Clear cache" button (audit log `performance.cache_cleared`). |

Settings (Admin → Settings → System → Performance):

| Setting | Default | Meaning |
|---|---|---|
| `performance.rum_enabled` | on | Measure pages of signed-in users in the customer area and the administration. |
| `performance.rum_website` | **off** | Also measure the public website (website and marketing pages) and every page of visitors who are not signed in. |
| `performance.rum_sample_percent` | 10 | Share of page views that are measured. |

**Privacy (design goal, not legal advice):** the measurement sets and reads no cookies or local storage, sends no identifier, user ID, URL or query string, and the server stores neither the IP address nor the user agent with the data – only daily counts per page type and value range, which cannot be related to a person. The beacon is an ordinary request, so the web server's access log and the short-lived rate-limit counter (SHA-256 of the client address, expires after 10 minutes, like every public form) see the address as for any page view; the browser sends existing session cookies with same-origin beacons, the endpoint does not use or store them (the session only decides whether the page belonged to a signed-in user). The intention is that no consent is needed because nothing is stored on or read from the device and no personal data is processed for the statistics; because this depends on the jurisdiction and the overall setup, **have it reviewed by your data protection officer or lawyer** and mention the measurement in the privacy policy before switching on `performance.rum_website`.

## PHP runtime in production

| Setting | Docker image | Why |
|---|---|---|
| OPcache | `opcache.enable=1`, `opcache.validate_timestamps=0`, `memory_consumption=128`, `max_accelerated_files=20000`, `interned_strings_buffer=16` (`.docker/php/nebrix.ini`) | Compiled code stays in shared memory; without timestamp checks PHP does not `stat()` every file on every request. The container is replaced on every deployment, which clears OPcache. **On other hosts** with `validate_timestamps=0`, restart PHP-FPM/Apache (or call `opcache_reset()` from the web SAPI) after every update – otherwise the old code keeps running. |
| Path cache | `realpath_cache_size=4096K`, `realpath_cache_ttl=600` | Fewer `stat()` calls for includes and templates. |
| Twig | Compiled templates in `storage/cache/twig` whenever `APP_DEBUG` is off (it only takes effect with `APP_ENV=local` anyway); Twig invalidates the OPcache entry of a recompiled template itself. | Templates are compiled once. |
| Composer | `composer dump-autoload --no-dev --optimize --classmap-authoritative` in the image build | Classes are found in one array lookup; the file system is never searched. On other hosts run the same command after every update. |
| APCu | Not installed (optional) | The catalog cache uses `nx_public_cache` (one indexed read of ≈ 11 KB per page, ≈ 0.3 ms). With APCu (`pecl install apcu && docker-php-ext-enable apcu`, `CACHE_DRIVER=auto`) it is read from shared memory instead; the gain is about 1 ms per website page, so the image does without the extra build dependency. |
| Preloading | Off (optional) | `opcache.preload` could load the framework classes at server start. With the class map and `validate_timestamps=0` the measured gain for Nebrix is small, and every change needs a full restart; if wanted, point `opcache.preload` to a script that includes `vendor/autoload.php` and `require_once`s the files of `vendor/composer/autoload_classmap.php`, and set `opcache.preload_user=www-data`. |

**Admin → Performance → Production checks** (`Nebrix\Performance\ProductionChecks`) reports, from the web server's PHP: OPcache on, timestamp checks off, OPcache memory and file slots below 90 %, template cache active and writable, authoritative class map, catalog cache driver (APCu as an optional note), AVIF/WebP support of GD and – under Apache with mod_php – whether mod_brotli/mod_deflate are loaded. With `APP_ENV=production` failed checks are warnings and the admin dashboard shows a notice linking to the page; on other installations they are notes.

Checked in a container of the PHP 8.4 Apache image with the new GD build and `nebrix.ini` (`APP_ENV=production`): OPcache, timestamp checks, memory (22 of 128 MB), files (322 of 20,000), template cache, catalog cache, image formats (AVIF + WebP) and compression (mod_brotli, mod_deflate) passed; the class map was reported as a warning because that test container used the development `vendor/` of the checkout instead of the image's build stage (the build stage itself could not be run in the test environment: Composer had no network access there).

## Measurements

Demo data set: 68 public products (30 domain endings, 11 game server packages in 6 games, promotions on 4 products, a running sale on the vServer category), 5,000 customers, 20,000 services, 60,000 invoices, 40,000 transactions. "Before" is the code base before this work with the same data in its own database, measured right before "after" on the same machine (shared with other test runs, so single timings vary by about ±20 %; statement counts and bytes are exact).

### Server time and SQL statements per page

PHP 8.3 with OPcache (`php -S`, one worker), MariaDB 11.4 in Docker on the same host. PHP time = front controller to finished response, median of 20 requests after 3 warm-up requests.

| Page | Before: PHP ms / statements | After: PHP ms / statements |
|---|---|---|
| `/` | 24.0 / 92 | 6.3 / 3 |
| `/products` | 26.0 / 92 | 5.1 / 3 |
| `/products/vserver` | 23.9 / 92 | 6.1 / 3 |
| `/products/kvm` | 29.0 / 92 | 5.6 / 3 |
| `/products/gameserver` | 22.6 / 92 | 5.9 / 3 |
| `/products/gameserver/minecraft` | 24.7 / 92 | 6.1 / 3 |
| `/products/domains` | 24.9 / 92 | 5.0 / 3 |
| `/sitemap.xml` | 21.7 / 94 | 4.1 / 5 |
| `/store` (customer) | 19.1 / 55 | 7.6 / 8 |
| `/dashboard` (customer) | 8.2 / 10 | 6.3 / 10 |
| `/services` (customer) | 5.7 / 5 | 4.7 / 5 |
| `/admin` | 48.6 / 26 | 31.8 / 20 |
| `/admin/services` | 22.3 / 6 | 6.9 / 6 |

A website page that has to rebuild the catalog (first view after a change) runs 10 statements and takes about as long as before minus the N+1 queries.

### Browser: Apache container, Brotli/gzip, browser cache

Both versions in the PHP 8.4 Apache image with GD (before: original `nebrix.conf`/`security.conf`/`nebrix.ini` with Debian's default gzip; after: the new configuration), headless Chromium via Playwright, median of 5 runs, guests. LCP/CLS from `PerformanceObserver`, bytes = transfer size of the document and all resources. Desktop 1440×900 (DPR 1), mobile 390×844 (DPR 2). "Repeat" = the same page again in the same browser (cache kept).

| Page | Device | TTFB ms before → after | LCP ms before → after | CLS | Bytes first view before → after | Bytes repeat view before → after |
|---|---|---|---|---|---|---|
| `/` | desktop | 30 → 10 | 148 → 124 | 0 | 26,384 → 24,736 | 8,775 → 300 |
| `/products/vserver` | desktop | 29 → 11 | 136 → 128 | 0 | 23,911 → 22,165 | 6,302 → 300 |
| `/products/gameserver` | desktop | 30 → 11 | 140 → 136 | 0 | 106,982 → 35,423 | 4,430 → 300 |
| `/products/gameserver/minecraft` | desktop | 31 → 13 | 152 → 148 | 0 | 38,083 → 25,738 | 6,245 → 300 |
| `/` | mobile | 26 → 10 | 112 → 92 | 0 | 26,384 → 24,736 | 8,775 → 300 |
| `/products/vserver` | mobile | 30 → 14 | 108 → 116 | 0 | 23,911 → 22,165 | 6,302 → 300 |
| `/products/gameserver` | mobile | 24 → 12 | 96 → 84 | 0 | 106,982 → 38,534 | 4,430 → 300 |
| `/products/gameserver/minecraft` | mobile | 26 → 12 | 136 → 120 | 0 | 38,083 → 25,738 | 6,245 → 300 |

The lab runs on the same machine as the server, so LCP mostly shows rendering time; on real networks the byte savings (−67 % on the game picker through AVIF/WebP in the needed width, full page bodies replaced by 304s on repeat views) and the 3× faster server response weigh more. CLS was already 0; the explicit `width`/`height` of the images keep it there when images load late.

## Measuring

* **Server time and statements per page**: serve a copy with `php -d opcache.enable_cli=1 -S 127.0.0.1:8080 -t public router.php`, where the router boots `Nebrix\Core\Application` like `public/index.php`, counts statements with `Connection::listen()` and adds the PHP time and the count as response headers. Request each page 3 times as warm-up, then 20 times, and take the median.
* **Query budgets**: `vendor/bin/phpunit tests/Feature/Performance/QueryCountTest.php`.
* **Transferred bytes**: `curl -s -o /dev/null -w '%{size_download}' -H 'Accept-Encoding: br' <url>` (and `gzip`, `identity`) against the Apache container.
* **Browser metrics**: Playwright/Chromium, a new browser context per run (empty cache), `page.goto(url, {waitUntil: 'networkidle'})`, then in the page: `PerformanceObserver` for `largest-contentful-paint` and `layout-shift` (buffered), `performance.getEntriesByType('navigation')[0].responseStart` for TTFB and the sum of `transferSize` of the navigation and resource entries; repeat view = navigating to the page again in the same context.
* **Real visitors**: Admin → Performance (p75 per page type) once `performance.rum_enabled` / `performance.rum_website` are on.
* Measurement scripts note: automated Chromium reports `navigator.webdriver` and a `HeadlessChrome` user agent, which `rum.js` and `POST /rum` deliberately ignore.
