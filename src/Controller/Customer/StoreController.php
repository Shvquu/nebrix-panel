<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Billing\Cart\CartService;
use Nebrix\Billing\OrderException;
use Nebrix\Billing\OrderService;
use Nebrix\Billing\Coupons\CouponService;
use Nebrix\Catalog\BillingCycle;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Catalog\ProductConfigurator;
use Nebrix\Catalog\ProductPricing;
use Nebrix\Game\GameRepository;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Repository\ProductRepository;
use Nebrix\Security\RateLimiter;
use Nebrix\Service\Addon\AddonRepository;

final class StoreController extends Controller
{
    private const DOMAIN_CARDS = 12;

    /**
     * Services are set up right after the order. Without the customer's
     * express request to start before the withdrawal period ends, a consumer
     * who withdraws owes nothing for the time used (§ 357a (2) BGB), and the
     * right of withdrawal only expires early with that request (§ 356 (4) BGB).
     * The request is recorded in the audit log of the order.
     */
    public const IMMEDIATE_START_REQUIRED = 'Please confirm that we may start the service before the withdrawal period ends.';

    public function __construct(
        private readonly ProductRepository $products,
        private readonly OrderService $orders,
        private readonly RateLimiter $limiter,
        private readonly \Nebrix\Billing\Sales\SaleService $sales,
        private readonly AddonRepository $addons,
        private readonly CartService $carts,
        private readonly GameRepository $games,
        private readonly \Nebrix\Game\VariantChoice $variants,
        private readonly \Nebrix\Catalog\Location\LocationRepository $locations,
        private readonly \Nebrix\Catalog\Location\LocationChoice $locationChoice,
    ) {
    }

    public function index(Request $request): Response
    {
        // One read of the running sales and the customer group for all prices of the page.
        return $this->orders->previewing(fn (): Response => $this->listing($request));
    }

    private function listing(Request $request): Response
    {
        $user = $this->user($request);
        $groups = ProductCategory::groups();
        $group = $request->string('group');
        $group = array_key_exists($group, $groups) ? $group : '';
        $search = mb_substr(trim($request->string('search')), 0, 100);
        $category = $request->string('category');
        $category = array_key_exists($category, ProductCategory::labels()) ? $category : '';
        // Game servers: the customer chooses the game first (?game=slug shows its packages).
        $games = [];
        foreach ($this->games->active() as $row) {
            $games[(int) $row['id']] = $row;
        }
        $game = null;
        if ($request->string('game') !== '') {
            $game = $this->games->findActiveBySlug($request->string('game')) ?? throw HttpException::notFound();
            $group = 'gameserver';
        }
        $gameCards = [];
        $grouped = [];
        $moreDomains = 0;
        // Locations (data centres) of every product: flags on the cards (one query).
        $locations = $this->locations->orderableByProduct();
        foreach ($this->products->orderable($user->customerGroupId) as $product) {
            if ($group !== '' && !in_array((string) $product['category'], $groups[$group]['categories'], true)) {
                continue;
            }
            if ($category !== '' && $product['category'] !== $category) {
                continue;
            }
            $gameId = ($product['game_id'] ?? null) !== null ? (int) $product['game_id'] : null;
            // Products of a deactivated game are hidden with it; with a game chosen only its products count.
            if (($gameId !== null && !isset($games[$gameId])) || ($game !== null && $gameId !== (int) $game['id'])) {
                continue;
            }
            $product['game_name'] = $gameId !== null ? (string) $games[$gameId]['name'] : null;
            if ($search !== '' && mb_stripos($product['name'] . ' ' . $product['description'] . ' ' . $product['features'] . ' ' . $product['game_name'], $search) === false) {
                continue;
            }
            // Hundreds of imported TLDs: the most popular ones as cards, the rest through the search.
            if ($search === '' && $product['category'] === ProductCategory::DOMAIN && count($grouped[ProductCategory::DOMAIN] ?? []) >= self::DOMAIN_CARDS) {
                $moreDomains++;
                continue;
            }
            $product['quote'] = $this->orders->quote($product, $user->customerGroupId, $user);
            // Longer billing cycles with a discount: "save up to …".
            $cycles = ProductPricing::cycles($product);
            $product['cycle_count'] = count($cycles);
            $product['max_cycle_bp'] = $cycles !== [] ? max($cycles) : 0;
            // Server software the package offers (a select on the card with more than one).
            $noConfiguration = [];
            $choice = $gameId !== null ? $this->softwareChoice($product, null, $noConfiguration) : null;
            $product['software'] = $choice['choices'] ?? [];
            $product['software_selected'] = $choice['selected'] ?? null;
            $product['locations'] = \Nebrix\Catalog\Location\LocationChoice::supports((string) $product['category']) ? ($locations[(int) $product['id']] ?? []) : [];
            // Section headings of the website ("# Network") are not repeated in the shop cards.
            $product['feature_list'] = array_values(array_filter(array_map('trim', explode("\n", (string) $product['features'])), static fn (string $line): bool => $line !== '' && !str_starts_with($line, '#')));
            if ($gameId !== null && $game === null && $search === '') {
                // A card per game with its lowest price (per month, shown with the product's own cycle).
                $months = max(1, BillingCycle::months((string) $product['billing_cycle']));
                $card = $gameCards[$gameId] ?? ['game' => $games[$gameId], 'count' => 0, 'from' => null, 'per_month' => null];
                $card['count']++;
                if ($card['per_month'] === null || $product['quote']['recurring'] / $months < $card['per_month']) {
                    $card['per_month'] = $product['quote']['recurring'] / $months;
                    $card['from'] = ['amount' => (int) $product['quote']['recurring'], 'currency' => (string) $product['currency'], 'cycle' => (string) $product['billing_cycle']];
                }
                $gameCards[$gameId] = $card;
                $grouped[(string) $product['category']] ??= [];
                continue;
            }
            $grouped[(string) $product['category']][] = $product;
        }
        if ($game !== null) {
            $grouped[ProductCategory::MINECRAFT] ??= []; // the game's header, even when nothing can be ordered now
        }
        // Cards in the order of the games (sort order of Admin → Games).
        $gameCards = array_values(array_filter(array_map(static fn (int $id): ?array => $gameCards[$id] ?? null, array_keys($games))));

        return $this->render($request, 'customer/store/index.twig', [
            'game_cards' => $gameCards,
            'game' => $game,
            'grouped' => $grouped,
            'more_domains' => $moreDomains,
            'sale' => $this->sales->banner(),
            'groups' => $groups,
            'group' => $group,
            'search' => $search,
            'categories' => ProductCategory::labels(),
            'cycles' => BillingCycle::labels(),
            'cart_count' => $this->carts->count($user->id),
        ]);
    }

    public function show(Request $request, string $slug): Response
    {
        $user = $this->user($request);
        $product = $this->findOrderable($slug, $user->customerGroupId);
        $coupon = mb_substr(trim($request->string('coupon')), 0, 40);
        // Checking codes is limited, so that codes cannot be guessed by trying.
        if ($coupon !== '' && !$this->limiter->attempt('coupon-check:' . $user->id, 20, 3600)) {
            throw HttpException::tooManyRequests('Too many coupon checks. Please try again later.');
        }

        // Editing an item of the cart: its choice is the starting point.
        $cartItem = null;
        if (ctype_digit($request->string('cart_item'))) {
            $cartItem = $this->carts->item($user->id, (int) $request->string('cart_item'));
            if ($cartItem === null || $cartItem['product_id'] !== (int) $product['id']) {
                throw HttpException::notFound();
            }
        }

        // A configuration chosen on the website or carried over by the coupon form.
        $configuration = [];
        foreach (ProductConfigurator::optionNames((string) $product['category']) as $name) {
            $value = mb_substr($request->string($name), 0, 10);
            $configuration[$name] = $value === '' && $cartItem !== null && isset($cartItem['configuration'][$name]) ? (string) $cartItem['configuration'][$name] : $value;
        }

        // Values carried over from the website (e.g. the domain found by the domain search).
        $prefill = [];
        foreach (ProductCategory::get((string) $product['category'])['options'] as $name => $definition) {
            $value = $request->query($name);
            if (($definition['secret'] ?? false) !== true && is_string($value) && strlen($value) <= 253) {
                $prefill[$name] = $value;
            } elseif ($cartItem !== null && ($definition['secret'] ?? false) !== true && isset($cartItem['input'][$name])) {
                $prefill[$name] = $cartItem['input'][$name];
            }
        }

        // Server software (game variants): the choice from the website or the cart item; the
        // configurator starts at the memory the chosen software needs.
        $software = $this->softwareChoice($product, $request->query('server_software') ?? ($cartItem['input']['server_software'] ?? null), $configuration);

        // Location (data centre): the choice from the website or the cart item, else the first one.
        $locationChoices = $this->locationChoice->offered($product);
        $requestedLocation = $request->query('location') ?? ($cartItem['input']['location'] ?? null);
        $selectedLocation = $locationChoices[0]['id'] ?? null;
        foreach ($locationChoices as $choice) {
            if (is_string($requestedLocation) && $requestedLocation === (string) $choice['id']) {
                $selectedLocation = $choice['id'];
            }
        }

        // Billing cycle: chosen here or on the website (only cycles the product offers).
        $offered = ProductPricing::cycles($product);
        $cycle = $request->string('cycle');
        if (!array_key_exists($cycle, $offered)) {
            $cycle = $cartItem !== null && array_key_exists($cartItem['billing_cycle'], $offered) ? $cartItem['billing_cycle'] : (string) $product['billing_cycle'];
        }
        $code = $coupon !== '' ? $coupon : null;
        $quote = $this->orders->quote($product, $user->customerGroupId, $user, $code, $configuration, false, $cycle);
        $cycleQuotes = [];
        if (count($offered) > 1) {
            $default = $this->orders->quote($product, $user->customerGroupId, $user, null, $configuration);
            $defaultMonthly = $default['recurring'] / max(1, BillingCycle::months((string) $product['billing_cycle']));
            foreach (array_keys($offered) as $offer) {
                $q = $offer === $cycle ? $quote : $this->orders->quote($product, $user->customerGroupId, $user, $code, $configuration, false, $offer);
                $months = max(1, BillingCycle::months($offer));
                $cycleQuotes[$offer] = [
                    'cycle' => $offer,
                    'recurring' => $q['recurring'],
                    'per_month' => intdiv($q['recurring'] * 2 + $months, 2 * $months),
                    'total' => $q['total'],
                    'saving_bp' => $offered[$offer],
                    'saving' => max(0, (int) round($defaultMonthly * $months) - $q['recurring']),
                ];
            }
        }

        $addons = [];
        foreach ($this->addons->offeredFor($product) as $addon) {
            if (BillingCycle::isRecurring($cycle)) {
                $addons[] = $addon + ['period_price' => (int) $addon['price'] * max(1, BillingCycle::months($cycle)), 'selected' => (int) ($cartItem['addons'][(int) $addon['id']] ?? 0)];
            }
        }

        $game = ($product['game_id'] ?? null) !== null ? $this->games->find((int) $product['game_id']) : null;

        return $this->render($request, 'customer/store/order.twig', [
            'product' => $product,
            'game' => $game !== null && (int) $game['is_active'] === 1 ? $game : null,
            // The chosen resources ("8 GB memory, 2 cores, 1 database …"), singular/plural per value.
            'configuration_summary' => is_array($quote['configuration'] ?? null) ? ProductConfigurator::summary((string) $product['category'], $quote['configuration']) : [],
            'prefill' => $prefill,
            'options' => ProductCategory::get((string) $product['category'])['options'],
            'ranges' => ProductConfigurator::ranges($product),
            'quote' => $quote,
            // Domains: the first year of a transfer can cost something else than a registration.
            'transfer_quote' => $product['category'] === ProductCategory::DOMAIN ? $this->orders->quote($product, $user->customerGroupId, $user, $code, [], true) : null,
            'coupon' => $coupon,
            'cycles' => BillingCycle::labels(),
            'cycle' => $cycle,
            'cycle_quotes' => $cycleQuotes,
            'addons' => $addons,
            'cart_item' => $cartItem,
            'require_legal' => true,
            // Servers: offered templates and the customer's SSH keys.
            'server_order' => $this->container->get(\Nebrix\Server\ServerOrderOptions::class)->forProduct($product, $user),
            'software' => $software,
            'locations' => $locationChoices,
            'selected_location' => $selectedLocation !== null ? (int) $selectedLocation : null,
        ]);
    }

    /**
     * Server software choices of the order page: the variants the package
     * offers (configurator: every variant it can reach), the selected one
     * (a valid choice, else the default) and the lowest memory of the
     * configurator for it – which raises $configuration['memory_gb'].
     *
     * @param array<string, mixed> $product
     * @param array<string, string> $configuration
     * @return array{choices: list<array<string, mixed>>, selected: int|null, offered: int, memory_floor: int|null}
     */
    private function softwareChoice(array $product, mixed $requested, array &$configuration): array
    {
        $offered = $this->variants->offered($product);
        $choices = \Nebrix\Game\VariantOffer::forPackage($product, $offered);
        $selected = null;
        foreach ($choices as $variant) {
            if (is_string($requested) && $requested === (string) $variant['id']) {
                $selected = $variant;
            }
        }
        if ($selected === null) {
            $default = \Nebrix\Game\VariantOffer::default($offered);
            $selected = $default !== null && in_array($default, $choices, true) ? $default : \Nebrix\Game\VariantOffer::default($choices);
        }
        $floor = null;
        $ranges = ProductConfigurator::ranges($product);
        if ($ranges !== null && isset($ranges['memory_gb'])) {
            $floor = min($ranges['memory_gb']['max'], \Nebrix\Game\VariantOffer::minimumGb($selected, $ranges['memory_gb']['min']));
            if ((int) ($configuration['memory_gb'] ?? 0) < $floor) {
                $configuration['memory_gb'] = (string) $floor;
            }
        }

        return [
            'choices' => $choices,
            'selected' => $selected !== null ? (int) $selected['id'] : null,
            'offered' => count($offered),
            'memory_floor' => $floor,
        ];
    }

    public function order(Request $request, string $slug): Response
    {
        $user = $this->user($request);
        $product = $this->findOrderable($slug, $user->customerGroupId);
        $this->validate($request, ['accept_terms' => 'bool', 'start_immediately' => 'bool']);
        if ($request->input('accept_terms') !== '1') {
            throw \Nebrix\Security\ValidationException::withMessages(['accept_terms' => 'Please accept the terms to place the order.']);
        }
        if ($request->input('start_immediately') !== '1') {
            throw \Nebrix\Security\ValidationException::withMessages(['start_immediately' => self::IMMEDIATE_START_REQUIRED]);
        }

        $key = 'order:' . $user->id;
        if (!$this->limiter->attempt($key, 10, 3600)) {
            throw HttpException::tooManyRequests('You have placed many orders in a short time. Please try again later.');
        }

        $options = self::optionsFrom($request, $product);
        $cycle = $request->string('cycle') !== '' ? $request->string('cycle') : null;

        try {
            $coupon = mb_substr(trim($request->string('coupon')), 0, 40);
            $result = $this->orders->place($user, (int) $product['id'], $options, $request->clientIp(), $coupon !== '' ? $coupon : null, $cycle, self::addonsFrom($request));
        } catch (\Nebrix\Billing\Coupons\CouponException $exception) {
            // Back to the order page: the customer can correct or remove the code.
            $this->flash($request, 'error', $exception->getMessage());

            return $this->redirect('/store/' . $product['slug'] . $this->configurationQuery($product, $options));
        } catch (OrderException $exception) {
            $this->flash($request, 'error', $exception->getMessage());

            return $this->redirect('/store');
        }

        $this->audit($request, 'order.placed', 'order', $result['order_id'], ['product' => (int) $product['id'], 'coupon' => $coupon !== '' ? CouponService::normalize($coupon) : null, 'immediate_start_requested' => true]);
        $this->container->get(\Nebrix\Marketing\ReviewInvitations::class)->consentFromForm($request, $user->id, 'checkout');
        $this->flash($request, 'success', $result['paid']
            ? 'Thank you for your order! Your service is being set up.'
            : 'Thank you for your order! Please pay the invoice to start the setup.');

        return $this->redirect('/invoices/' . $result['invoice_id']);
    }

    /**
     * The product options and configurator values of an order form.
     *
     * @param array<string, mixed> $product
     * @return array<string, mixed>
     */
    public static function optionsFrom(Request $request, array $product): array
    {
        $options = [];
        foreach (array_keys(ProductCategory::get((string) $product['category'])['options']) as $name) {
            $options[$name] = $request->input($name);
        }
        if (ProductConfigurator::enabled($product)) {
            foreach (ProductConfigurator::optionNames((string) $product['category']) as $name) {
                $options[$name] = $request->input($name);
            }
        }
        // The location (data centre), validated by the order service.
        $location = $request->input('location');
        if (is_string($location) && $location !== '') {
            $options['location'] = $location;
        }

        return $options;
    }

    /**
     * Add-ons of an order form: addons[ID] = quantity (validated by the order service).
     *
     * @return array<int|string, mixed>
     */
    public static function addonsFrom(Request $request): array
    {
        $addons = $request->input('addons');

        return is_array($addons) ? array_slice($addons, 0, 20, true) : [];
    }

    /**
     * Keeps the chosen configuration when the customer is sent back to the order page.
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed> $options
     */
    private function configurationQuery(array $product, array $options): string
    {
        if (!ProductConfigurator::enabled($product)) {
            return '';
        }
        $query = [];
        foreach (ProductConfigurator::optionNames((string) $product['category']) as $name) {
            if (is_string($options[$name] ?? null) && preg_match('/^\d{1,6}$/', $options[$name]) === 1) {
                $query[$name] = $options[$name];
            }
        }

        return $query !== [] ? '?' . http_build_query($query) : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrderable(string $slug, ?int $groupId): array
    {
        $product = $this->products->findBySlug($slug);
        // Same rules as the order service (incl. the game: products of a deactivated game are not offered).
        if ($product === null || !$this->products->isOrderable($product, $groupId)
            || ($product['stock'] !== null && (int) $product['stock'] <= 0)) {
            throw HttpException::notFound();
        }

        return $product;
    }
}
