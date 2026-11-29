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

## Measurements

Demo data set: 68 public products (30 domain endings, 11 game server packages in 6 games, promotions on 4 products, a running sale on the vServer category), 5,000 customers, 20,000 services, 60,000 invoices, 40,000 transactions. PHP 8.3 with OPcache (`php -S`, one worker), MariaDB 11.4 in Docker on the same machine. PHP time = from the front controller to the finished response (median of 20 requests after 3 warm-up requests). The machine was shared with other test runs, so single numbers vary by ±20 %; the query counts are exact.

| Page | Before: PHP ms / statements | After: PHP ms / statements |
|---|---|---|
| `/` | 23.8 / 92 | 6.7 / 3 |
| `/products` | 22.5 / 92 | 5.3 / 3 |
| `/products/vserver` | 29.6 / 92 | 6.9 / 3 |
| `/products/kvm` | 26.1 / 92 | 6.0 / 3 |
| `/products/gameserver` | 20.6 / 92 | 5.7 / 3 |
| `/products/gameserver/minecraft` | 24.7 / 92 | 6.1 / 3 |
| `/products/domains` | 23.6 / 92 | 5.3 / 3 |
| `/sitemap.xml` | 19.8 / 94 | 4.6 / 5 |
| `/store` (customer) | 21.1 / 55 | 7.9 / 8 |
| `/dashboard` (customer) | 8.9 / 10 | 7.9 / 10 |
| `/services` (customer) | 5.4 / 5 | 5.7 / 5 |
| `/admin` | 52.1 / 26 | 31.6 / 20 |
| `/admin/services` | 26.0 / 6 | 8.2 / 6 |

Before = the code base before this work (same data, same server, measured right before the "after" run). The HTML of every page is byte-for-byte the same size before and after.

How to repeat the measurement: see "Measuring" below.

## Measuring

* **Server time and statements per page**: serve a copy with `php -d opcache.enable_cli=1 -S 127.0.0.1:8080 -t public router.php`, where the router boots `Nebrix\Core\Application` like `public/index.php`, counts statements with `Connection::listen()` and adds the PHP time and the count as response headers. Request each page 3 times as warm-up, then 20 times, and take the median.
* **Query budgets**: `vendor/bin/phpunit tests/Feature/Performance/QueryCountTest.php`.
