<?php

declare(strict_types=1);

namespace Nebrix\Website;

use Nebrix\Billing\Money;
use Nebrix\Billing\OrderService;
use Nebrix\Billing\Sales\SaleService;
use Nebrix\Catalog\BillingCycle;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Catalog\ProductConfigurator;
use Nebrix\Catalog\ProductPricing;
use Nebrix\Game\GameRepository;
use Nebrix\Game\GameVariantRepository;
use Nebrix\Game\VariantOffer;
use Nebrix\Repository\ProductRepository;
use Nebrix\Settings\SettingsRepository;

/**
 * Products for the public website: active, visible products that are not
 * reserved for a customer group (sold-out ones are shown as sold out), with
 * consumer prices (VAT included, as required for offers to consumers) and
 * running promotions with the previous lowest price (§ 11 PAngV).
 */
final class WebsiteCatalog
{
    /**
     * Product pages of the website: address => categories, title, icon, teaser.
     *
     * @var array<string, array{categories: list<string>, title: string, icon: string, teaser: string}>
     */
    public const PAGES = [
        'vserver' => ['categories' => [ProductCategory::LXC], 'title' => 'vServer (LXC)', 'icon' => 'server', 'teaser' => 'Lightweight Linux containers with full root access – ideal for websites, bots and services.'],
        'kvm' => ['categories' => [ProductCategory::VPS], 'title' => 'KVM server', 'icon' => 'cpu', 'teaser' => 'Fully virtualised servers with their own kernel and console access.'],
        'dedicated' => ['categories' => [ProductCategory::DEDICATED], 'title' => 'Dedicated server', 'icon' => 'box', 'teaser' => 'Hardware for you alone – full performance without sharing.'],
        'gameserver' => ['categories' => [ProductCategory::MINECRAFT], 'title' => 'Game server', 'icon' => 'gamepad', 'teaser' => 'Game servers with web interface, backups and databases.'],
        'teamspeak' => ['categories' => [ProductCategory::TEAMSPEAK], 'title' => 'TeamSpeak', 'icon' => 'headset', 'teaser' => 'Your own TeamSpeak 3 server, ready in seconds.'],
        'webhosting' => ['categories' => [ProductCategory::WEBHOSTING], 'title' => 'Webhosting', 'icon' => 'layers', 'teaser' => 'Websites, e-mail and databases with Plesk.'],
        'domains' => ['categories' => [ProductCategory::DOMAIN], 'title' => 'Domains', 'icon' => 'globe', 'teaser' => 'Register your domain or bring it with you.'],
        'email' => ['categories' => [ProductCategory::MAIL], 'title' => 'E-mail hosting', 'icon' => 'mail', 'teaser' => 'Professional e-mail addresses with your own domain – with webmail, spam filter and calendar.'],
        'cloud' => ['categories' => [ProductCategory::NEXTCLOUD], 'title' => 'Cloud storage', 'icon' => 'cloud', 'teaser' => 'Nextcloud storage for files, calendars and contacts.'],
    ];

    /** Game fields the website uses (the cached catalog keeps only these). */
    private const GAME_FIELDS = ['id', 'slug', 'name', 'short_description', 'description', 'image', 'sort_order', 'min_memory_mb', 'min_disk_mb', 'min_cpu_percent', 'updated_at'];

    /**
     * Prepared products, active games and running sales of this request
     * (from CatalogCache, which validates them against the database).
     *
     * @var array{products: list<array<string, mixed>>, games: array<int, array<string, mixed>>, sales: list<array<string, mixed>>}|null
     */
    private ?array $snapshot = null;

    /** @var array<string, list<array<string, mixed>>> prepared products per page (one request) */
    private array $byPage = [];

    public function __construct(
        private readonly ProductRepository $repository,
        private readonly SettingsRepository $settings,
        private readonly SaleService $sales,
        private readonly GameRepository $games,
        private readonly CatalogCache $cache,
        private readonly GameVariantRepository $variants,
    ) {
    }

    /**
     * A copy with empty caches for one request (the container shares this
     * service; prices and products must never come from an earlier request
     * without the checks of CatalogCache).
     */
    public function forRequest(): self
    {
        return new self($this->repository, $this->settings, $this->sales, $this->games, $this->cache, $this->variants);
    }

    /**
     * Pages that have at least one product, with the lowest available price.
     *
     * @return array<string, array{categories: list<string>, title: string, icon: string, teaser: string, count: int, from: array{gross: int, currency: string, cycle: string}|null}>
     */
    public function pages(): array
    {
        $pages = [];
        foreach (self::PAGES as $key => $page) {
            $products = $this->productsOf($key);
            if ($products === []) {
                continue;
            }
            $cheapest = null;
            foreach ($products as $product) {
                if (!$product['sold_out'] && ($cheapest === null || $product['price_gross'] < $cheapest['gross'])) {
                    $cheapest = ['gross' => $product['price_gross'], 'currency' => $product['currency'], 'cycle' => $product['billing_cycle']];
                }
            }
            $pages[$key] = $page + ['count' => count($products), 'from' => $cheapest];
        }

        return $pages;
    }

    /**
     * Pages grouped like the product groups of the customer area (menu).
     *
     * @return array<string, array{label: string, icon: string, pages: array<string, array<string, mixed>>}>
     */
    public function menu(): array
    {
        $menu = [];
        foreach (ProductCategory::groups() as $key => $group) {
            $menu[$key] = ['label' => $group['label'], 'icon' => $group['icon'], 'pages' => []];
        }
        foreach ($this->pages() as $key => $page) {
            $menu[ProductCategory::groupOf($page['categories'][0])]['pages'][$key] = $page;
        }

        return array_filter($menu, static fn (array $group): bool => $group['pages'] !== []);
    }

    /**
     * Products of one page, prepared for display.
     *
     * @return list<array<string, mixed>>
     */
    public function productsOf(string $page): array
    {
        if (isset($this->byPage[$page])) {
            return $this->byPage[$page];
        }
        $categories = self::PAGES[$page]['categories'] ?? [];

        return $this->byPage[$page] = array_values(array_filter($this->snapshot()['products'], static fn (array $product): bool => in_array($product['category'], $categories, true)));
    }

    /**
     * Tabs of a product page: one per game, product line and kind
     * (configurator, packages), in the order of the products. The title is
     * the product line and/or the game (null: the kind alone names the tab).
     *
     * @param int|null $game null = all products, 0 = products without a game, ID = products of that game
     * @return list<array{key: string, line: string|null, title: string|null, game: int|null, kind: string, products: list<array<string, mixed>>, sold_out: bool}>
     */
    public function tabs(string $page, ?int $game = null): array
    {
        $tabs = [];
        foreach ($this->productsFor($page, $game) as $product) {
            $kind = $product['configurator'] !== null ? 'configurator' : 'packages';
            $key = $kind . ':' . ($product['game_id'] ?? '') . ':' . ($product['line'] ?? '');
            // On the page of one game its name is the heading; elsewhere the tab names the game.
            $gameName = $game === null && $product['game_id'] !== null ? (string) ($this->activeGames()[$product['game_id']]['name'] ?? '') : '';
            $title = implode(' · ', array_filter([$gameName, (string) ($product['line'] ?? '')], static fn (string $part): bool => $part !== ''));
            if ($title === '' && $game !== null && $game > 0) {
                $title = (string) ($this->activeGames()[$game]['name'] ?? '');
            }
            $tabs[$key] ??= ['key' => 'tab-' . substr(hash('sha256', $key), 0, 10), 'line' => $product['line'], 'title' => $title !== '' ? $title : null, 'game' => $product['game_id'], 'kind' => $kind, 'products' => [], 'sold_out' => true];
            $tabs[$key]['products'][] = $product;
            $tabs[$key]['sold_out'] = $tabs[$key]['sold_out'] && $product['sold_out'];
        }

        return array_values($tabs);
    }

    /**
     * Running promotions of a page (or of one game on it): highest discount,
     * earliest end, whether stock is limited.
     *
     * @param int|null $game see tabs()
     * @return array{bp: int, percent: string, ends_at: string, limited: bool, permanent: bool, name: string|null}|null
     */
    public function promotion(string $page, ?int $game = null): ?array
    {
        $promotion = null;
        foreach ($this->productsFor($page, $game) as $product) {
            if ($product['promo'] === null || $product['sold_out']) {
                continue;
            }
            $bp = max($promotion['bp'] ?? 0, $product['promo']['bp']);
            $promotion = [
                'bp' => $bp,
                'percent' => rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.'),
                'ends_at' => min($promotion['ends_at'] ?? $product['promo']['ends_at'], $product['promo']['ends_at']),
                'limited' => ($promotion['limited'] ?? false) || $product['stock'] !== null,
                'permanent' => ($promotion['permanent'] ?? true) && $product['promo']['permanent'],
                'name' => $promotion['name'] ?? $product['promo']['name'],
            ];
        }

        return $promotion;
    }

    /**
     * Game picker of the game server page: active games with public
     * products, each with the lowest price (incl. promotions, like the
     * prices on the page) and whether everything is sold out.
     *
     * @return list<array{id: int, slug: string, name: string, short_description: string, image: string|null, count: int, sold_out: bool, promo: bool, from: array{gross: int, currency: string, cycle: string}|null, updated_at: string}>
     */
    public function games(): array
    {
        $cards = [];
        foreach ($this->activeGames() as $id => $game) {
            $products = $this->productsFor('gameserver', $id);
            if ($products === []) {
                continue;
            }
            $cards[] = [
                'id' => $id,
                'slug' => (string) $game['slug'],
                'name' => (string) $game['name'],
                'short_description' => (string) ($game['short_description'] ?? ''),
                'image' => $game['image'] !== null ? (string) $game['image'] : null,
                'count' => count($products),
                'sold_out' => array_filter($products, static fn (array $p): bool => !$p['sold_out']) === [],
                'promo' => array_filter($products, static fn (array $p): bool => $p['promo'] !== null && !$p['sold_out']) !== [],
                'from' => self::cheapest($products),
                'updated_at' => (string) $game['updated_at'],
            ];
        }

        return $cards;
    }

    /**
     * An active game with public products (its page), or null.
     *
     * @return array<string, mixed>|null
     */
    public function game(string $slug): ?array
    {
        foreach ($this->games() as $card) {
            if ($card['slug'] === $slug) {
                return $card + ['game' => $this->activeGames()[$card['id']]];
            }
        }

        return null;
    }

    /**
     * The lowest price of the products that are not sold out, compared per
     * month (a quarterly package is not "cheaper" than a monthly one only
     * because of its period) and shown with the product's own billing cycle.
     *
     * @param list<array<string, mixed>> $products presented products
     * @return array{gross: int, currency: string, cycle: string}|null
     */
    public static function cheapest(array $products): ?array
    {
        $cheapest = null;
        $best = null;
        foreach ($products as $product) {
            if ($product['sold_out']) {
                continue;
            }
            $perMonth = (int) $product['price_gross'] / max(1, (int) $product['cycle_months']);
            if ($best === null || $perMonth < $best) {
                $best = $perMonth;
                $cheapest = ['gross' => (int) $product['price_gross'], 'currency' => (string) $product['currency'], 'cycle' => (string) $product['billing_cycle']];
            }
        }

        return $cheapest;
    }

    /**
     * Products of a page, optionally of one game (ID) or without a game (0).
     *
     * @return list<array<string, mixed>>
     */
    private function productsFor(string $page, ?int $game): array
    {
        $products = $this->productsOf($page);
        if ($game === null) {
            return $products;
        }

        return array_values(array_filter($products, static fn (array $p): bool => $game === 0 ? $p['game_id'] === null : $p['game_id'] === $game));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function activeGames(): array
    {
        return $this->snapshot()['games'];
    }

    /**
     * The domain product for a domain name (longest matching TLD), or null.
     *
     * @return array<string, mixed>|null
     */
    public function domainProduct(string $domain): ?array
    {
        $best = null;
        foreach ($this->productsOf('domains') as $product) {
            $tld = (string) $product['tld'];
            if ($tld !== '' && !$product['sold_out'] && str_ends_with($domain, '.' . $tld) && strlen($domain) > strlen($tld) + 1
                && ($best === null || strlen($tld) > strlen((string) $best['tld']))) {
                $best = $product;
            }
        }

        return $best;
    }

    /**
     * Normalises what visitors type ("https://www.Example.de/") to a domain
     * name, or null when it is none.
     */
    public static function normaliseDomain(string $input): ?string
    {
        $domain = self::lowerAscii($input);
        // "www.example.de" means the domain example.de.
        if ($domain !== null && str_starts_with($domain, 'www.') && substr_count($domain, '.') >= 2) {
            $domain = substr($domain, 4);
        }

        return $domain !== null && preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $domain) === 1 ? $domain : null;
    }

    /**
     * A name without ending ("mein-projekt") for the search over the popular
     * endings, or null.
     */
    public static function normaliseLabel(string $input): ?string
    {
        $label = self::lowerAscii($input);

        return $label !== null && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label) === 1 ? $label : null;
    }

    /**
     * The running sale for the site-wide banner (highest discount), or null.
     *
     * @return array<string, mixed>|null
     */
    public function bannerSale(): ?array
    {
        foreach ($this->snapshot()['sales'] as $sale) {
            if ($sale['show_banner']) {
                return $sale;
            }
        }

        return null;
    }

    /** VAT included in website prices (0 for small businesses under § 19 UStG). */
    public function taxRate(int $productRateBp): int
    {
        return $this->settings->bool('tax.small_business') ? 0 : $productRateBp;
    }

    public function smallBusiness(): bool
    {
        return $this->settings->bool('tax.small_business');
    }

    private static function lowerAscii(string $input): ?string
    {
        $value = mb_strtolower(trim($input));
        $value = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value);
        $value = rtrim(explode('/', $value, 2)[0], '.');
        if (preg_match('/[^\x20-\x7e]/', $value) === 1) {
            if (!function_exists('idn_to_ascii')) {
                return null;
            }
            $ascii = idn_to_ascii($value, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $value = is_string($ascii) ? $ascii : '';
        }

        return $value !== '' ? $value : null;
    }

    /**
     * @return array{products: list<array<string, mixed>>, games: array<int, array<string, mixed>>, sales: list<array<string, mixed>>}
     */
    private function snapshot(): array
    {
        /** @var array{products: list<array<string, mixed>>, games: array<int, array<string, mixed>>, sales: list<array<string, mixed>>} */
        return $this->snapshot ??= $this->cache->remember($this->build(...));
    }

    /**
     * Builds the catalog for a moment: active games, running sales and the
     * public products prepared for display (ONE query for the price history
     * of all promoted products), and the next moment the result changes by
     * time alone (a promotion or sale starts or ends, a recorded price
     * enters or leaves the 30-day window of a previous price).
     *
     * @return array{data: array{products: list<array<string, mixed>>, games: array<int, array<string, mixed>>, sales: list<array<string, mixed>>}, changes_at: string|null}
     */
    private function build(\DateTimeImmutable $now): array
    {
        $nowString = $now->format('Y-m-d H:i:s');
        $games = [];
        foreach ($this->games->active() as $game) {
            $games[(int) $game['id']] = array_intersect_key($game, array_flip(self::GAME_FIELDS));
        }
        $sales = $this->sales->running($now);
        // Products of a deactivated game are hidden with it.
        $rows = array_values(array_filter(
            $this->repository->publicListing(),
            static fn (array $product): bool => ($product['game_id'] ?? null) === null || isset($games[(int) $product['game_id']]),
        ));
        $changes = [$this->sales->nextChange($now)];
        $discounts = [];
        foreach ($rows as $product) {
            // Product promotion or global sale – the higher discount (they never add up).
            $discounts[(int) $product['id']] = ProductPricing::discounts($product, SaleService::bestFor($sales, $product), $now);
            if ((int) ($product['promo_bp'] ?? 0) > 0) {
                $changes[] = (string) ($product['promo_starts_at'] ?? '') > $nowString ? (string) $product['promo_starts_at'] : null;
                $changes[] = (string) ($product['promo_ends_at'] ?? '') > $nowString ? (string) $product['promo_ends_at'] : null;
            }
        }
        $histories = $this->repository->priceHistories(array_keys(array_filter($discounts, static fn (array $d): bool => $d['first_bp'] > 0)));
        $variantsByGame = $games !== [] ? $this->variants->activeByGame() : [];
        $products = [];
        foreach ($rows as $product) {
            $id = (int) $product['id'];
            $offered = ($product['game_id'] ?? null) !== null ? VariantOffer::forProduct($product, $variantsByGame[(int) $product['game_id']] ?? []) : [];
            $products[] = $this->present($product, $discounts[$id], $histories[$id] ?? [], $nowString) + ['variants' => self::variantChoices($product, $offered)];
            if ($discounts[$id]['first_bp'] > 0 && $discounts[$id]['starts_at'] === null) {
                // No start: the window of the previous price ends now and moves with the clock.
                foreach ($histories[$id] ?? [] as $cycleRows) {
                    foreach ($cycleRows as $row) {
                        $leaves = (new \DateTimeImmutable($row['recorded_at'], new \DateTimeZone('UTC')))->modify('+30 days')->format('Y-m-d H:i:s');
                        $changes[] = $row['recorded_at'] > $nowString ? $row['recorded_at'] : ($leaves > $nowString ? $leaves : null);
                    }
                }
            }
        }
        $changes = array_values(array_filter($changes, static fn (?string $at): bool => $at !== null && $at !== ''));

        return [
            'data' => ['products' => $products, 'games' => $games, 'sales' => $sales],
            'changes_at' => $changes !== [] ? min($changes) : null,
        ];
    }

    /**
     * @param array<string, mixed> $product
     * @param array{permanent_bp: int, first_bp: int, sale: array<string, mixed>|null, starts_at: string|null, ends_at: string|null} $discounts
     * @param array<string, list<array{price: int, recorded_at: string}>> $history recorded list prices per cycle ('' = own cycle, ProductRepository::priceHistories())
     * @return array<string, mixed>
     */
    private function present(array $product, array $discounts, array $history, string $now): array
    {
        $rate = $this->taxRate((int) $product['tax_rate_bp']);
        $gross = static fn (int $net): int => $net + Money::tax($net, $rate);
        $config = is_array($product['provisioning_config']) ? $product['provisioning_config'] : [];
        $list = (int) $product['price'];
        $promoBp = $discounts['first_bp'];
        $promo = null;
        if ($promoBp > 0) {
            // Previous price = lowest list price of the 30 days before the promotion started (§ 11 PAngV).
            $reference = ProductRepository::lowestInHistory($history[''] ?? [], $discounts['starts_at'] ?? $now) ?? $list;
            $promoted = $list - $this->firstDiscount($list, (string) $product['billing_cycle'], $discounts);
            $promo = [
                'bp' => $promoBp,
                'percent' => rtrim(rtrim(number_format($promoBp / 100, 2, '.', ''), '0'), '.'),
                'permanent' => $discounts['first_bp'] === $discounts['permanent_bp'],
                'permanent_bp' => $discounts['permanent_bp'],
                // After the first billing period (first-period sales only).
                'then_gross' => $gross($list - Money::discount($list, $discounts['permanent_bp'])),
                'name' => $discounts['sale'] !== null ? (string) $discounts['sale']['name'] : null,
                'ends_at' => (string) $discounts['ends_at'],
                'reference_net' => $reference,
                'reference_gross' => $reference > $promoted ? $gross($reference) : null,
                'saving_gross' => $reference > $promoted ? $gross($reference) - $gross($promoted) : 0,
            ];
        }
        $net = $list - $this->firstDiscount($list, (string) $product['billing_cycle'], $discounts);
        // Net step prices: the browser previews the price like Money::tax(); the order page calculates the binding one.
        $ranges = ProductConfigurator::ranges($product);
        foreach ($ranges ?? [] as $name => $range) {
            // Scale below the slider: every value for short ranges, otherwise five evenly spread values.
            $count = intdiv($range['max'] - $range['min'], $range['step']);
            $ranges[$name]['ticks'] = $count <= 16
                ? range($range['min'], $range['max'], $range['step'])
                : array_values(array_unique(array_map(static fn (int $n): int => $range['min'] + (int) round($count * $n / 4) * $range['step'], range(0, 4))));
        }
        $register = ProductPricing::domainFirstYear($product, false);
        $transfer = ProductPricing::domainFirstYear($product, true);

        // Billing cycles the product offers: price per period and per month, saving against the
        // product's own cycle and the previous price of a promotion per cycle (§ 11 PAngV).
        $cycles = [];
        $default = (string) $product['billing_cycle'];
        foreach (ProductPricing::cycles($product) as $cycle => $cycleBp) {
            $months = max(1, BillingCycle::months($cycle));
            $cycleList = ProductPricing::cyclePrice($product, $cycle);
            $cycleNet = $cycleList - $this->firstDiscount($cycleList, $cycle, $discounts);
            $undiscounted = ProductPricing::undiscounted($list, $default, $cycle);
            $cycleReference = $promo !== null
                ? (ProductRepository::lowestInHistory($history[$cycle === $default ? '' : $cycle] ?? [], $discounts['starts_at'] ?? $now) ?? $cycleList)
                : $cycleList;
            $cycles[] = [
                'cycle' => $cycle,
                'default' => $cycle === $default,
                'months' => $months,
                'num' => BillingCycle::months($cycle),
                'den' => max(1, BillingCycle::months($default)),
                'bp' => $cycleBp,
                'percent' => rtrim(rtrim(number_format($cycleBp / 100, 2, '.', ''), '0'), '.'),
                'net' => $cycleList,
                'gross' => $gross($cycleNet),
                'per_month_gross' => intdiv($gross($cycleNet) * 2 + $months, 2 * $months),
                'saving_gross' => max(0, $gross($undiscounted - Money::discount($undiscounted, $promoBp)) - $gross($cycleNet)),
                'then_gross' => $gross($cycleList - Money::discount($cycleList, $discounts['permanent_bp'])),
                'reference_net' => $cycleReference,
                'reference_gross' => $promo !== null && $cycleReference > $cycleNet ? $gross($cycleReference) : null,
            ];
        }

        return [
            'id' => (int) $product['id'],
            'slug' => (string) $product['slug'],
            'name' => (string) $product['name'],
            'category' => (string) $product['category'],
            'game_id' => ($product['game_id'] ?? null) !== null ? (int) $product['game_id'] : null,
            'line' => trim((string) ($product['website_line'] ?? '')) !== '' ? trim((string) $product['website_line']) : null,
            'description' => (string) ($product['description'] ?? ''),
            'sections' => self::sections((string) ($product['features'] ?? '')),
            'currency' => (string) $product['currency'],
            'billing_cycle' => (string) $product['billing_cycle'],
            'recurring' => BillingCycle::isRecurring((string) $product['billing_cycle']),
            'net' => $list,
            'price_gross' => $gross($net),
            'setup_gross' => $gross((int) $product['setup_fee']),
            'tax_rate_bp' => $rate,
            'promo' => $promo,
            'stock' => $product['stock'] !== null ? (int) $product['stock'] : null,
            'sold_out' => $product['stock'] !== null && (int) $product['stock'] <= 0,
            'specs' => self::specs((string) $product['category'], $config),
            'tld' => $product['category'] === ProductCategory::DOMAIN ? ltrim(mb_strtolower((string) ($config['tld'] ?? '')), '.') : '',
            'register_gross' => $register !== null ? $gross($register) : $gross($net),
            'transfer_gross' => $transfer !== null ? $gross($transfer) : $gross($net),
            'configurator' => $ranges,
            // For the configurator preview: the cap of first-period-only discounts (months, 0 = none).
            'first_period_cap_months' => $this->firstPeriodCapMonths(),
            'cycle_months' => BillingCycle::months((string) $product['billing_cycle']),
            'popular' => (int) $product['sort_order'] < 1000,
            'cycles' => $cycles,
        ];
    }

    /**
     * Discount of the first billing period like an order (OrderService):
     * the permanent promotion/sale plus the first-period-only part, which is
     * limited by orders.first_period_discount_cap_months – so the website
     * never shows a lower first price than the order charges.
     *
     * @param array{permanent_bp: int, first_bp: int} $discounts
     */
    private function firstDiscount(int $list, string $cycle, array $discounts): int
    {
        $permanent = Money::discount($list, $discounts['permanent_bp']);
        $once = Money::discount($list, $discounts['first_bp']) - $permanent;

        return $permanent + max(0, min($once, OrderService::firstPeriodCap($list, $cycle, $this->firstPeriodCapMonths())));
    }

    private function firstPeriodCapMonths(): int
    {
        return max(0, $this->settings->int('orders.first_period_discount_cap_months'));
    }

    /**
     * Feature list with optional headings: a line "# Network" starts a
     * section; lines before the first heading form a section without title.
     *
     * @return list<array{title: string|null, items: list<string>}>
     */
    public static function sections(string $features): array
    {
        $sections = [];
        $current = ['title' => null, 'items' => []];
        foreach (preg_split('/\R/', $features) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#')) {
                if ($current['title'] !== null || $current['items'] !== []) {
                    $sections[] = $current;
                }
                $current = ['title' => trim(ltrim($line, '#')), 'items' => []];
                continue;
            }
            $current['items'][] = $line;
        }
        if ($current['title'] !== null || $current['items'] !== []) {
            $sections[] = $current;
        }

        return $sections;
    }

    /**
     * Server software a card offers (same rules as the order, VariantChoice):
     * packages list the variants their memory allows, configurators every
     * variant with its minimum memory (the slider starts there). "selected"
     * marks the variant used without a choice.
     *
     * @param array<string, mixed> $product
     * @param list<array<string, mixed>> $offered VariantOffer::forProduct()
     * @return list<array{id: int, name: string, description: string, min_memory_gb: int, selected: bool}>
     */
    private static function variantChoices(array $product, array $offered): array
    {
        $choices = VariantOffer::forPackage($product, $offered);
        $default = VariantOffer::default($offered);
        $selected = $default !== null && in_array($default, $choices, true) ? $default : VariantOffer::default($choices);
        $list = [];
        foreach ($choices as $variant) {
            $list[] = [
                'id' => (int) $variant['id'],
                'name' => (string) $variant['name'],
                'description' => (string) ($variant['description'] ?? ''),
                'min_memory_gb' => (int) ceil((int) ($variant['min_memory_mb'] ?? 0) / 1024),
                'selected' => $selected !== null && (int) $selected['id'] === (int) $variant['id'],
            ];
        }

        return $list;
    }

    /**
     * Technical data of a product ("Configuration" on the cards): text to
     * translate with its values; "count" selects the singular or plural
     * form of texts with "|" (Translator::plural()).
     *
     * @param array<string, mixed> $config
     * @return list<array{text: string, params: array<string, string>, count: int|null}>
     */
    private static function specs(string $category, array $config): array
    {
        $int = static fn (string $key): int => (int) ($config[$key] ?? 0);
        $gb = static fn (int $mb): string => $mb % 1024 === 0 ? (string) ($mb / 1024) : number_format($mb / 1024, 1, '.', '');
        $spec = static fn (string $text, array $params = [], ?int $count = null): array => ['text' => $text, 'params' => array_map('strval', $params), 'count' => $count];
        $counted = static fn (string $text, int $n): array => $spec($text, ['n' => $n], $n);
        $specs = match ($category) {
            ProductCategory::VPS, ProductCategory::LXC => [
                $counted(':n core|:n cores', $int('cores')),
                $spec(':n GB memory', ['n' => $gb($int('memory_mb'))]),
                $spec(':n GB storage', ['n' => $int('disk_gb')]),
                $int('rate_mbps') > 0 ? $spec(':n MB/s bandwidth', ['n' => $int('rate_mbps')]) : null,
            ],
            ProductCategory::MINECRAFT => [
                $spec(':n GB memory', ['n' => $gb($int('memory_mb'))]),
                $spec(':n GB storage', ['n' => $gb($int('disk_mb'))]),
                $int('cpu_percent') > 0 ? ($int('cpu_percent') % 100 === 0 ? $counted(':n core|:n cores', intdiv($int('cpu_percent'), 100)) : $spec(':n % CPU', ['n' => $int('cpu_percent')])) : null,
                $int('backups') > 0 ? $counted(':n backup|:n backups', $int('backups')) : null,
                $int('databases') > 0 ? $counted(':n database|:n databases', $int('databases')) : null,
                $int('allocations') > 0 ? $counted(':n additional port|:n additional ports', $int('allocations')) : null,
            ],
            ProductCategory::TEAMSPEAK => [$counted(':n slot|:n slots', $int('slots'))],
            ProductCategory::NEXTCLOUD => [$spec(':n GB storage', ['n' => $int('quota_gb')])],
            ProductCategory::MAIL => [
                $counted(':n mailbox|:n mailboxes', $int('mailboxes')),
                $spec(':n GB storage', ['n' => $int('quota_gb')]),
                $int('aliases') > 0 ? $counted(':n alias|:n aliases', $int('aliases')) : null,
            ],
            ProductCategory::DEDICATED => trim((string) ($config['hardware'] ?? '')) !== '' ? [$spec(':text', ['text' => trim((string) $config['hardware'])])] : [],
            default => [],
        };

        return array_values(array_filter($specs));
    }
}
