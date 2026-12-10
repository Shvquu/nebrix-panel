<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Billing\Money;
use Nebrix\Catalog\BillingCycle;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Catalog\ProductConfigurator;
use Nebrix\Database\Connection;
use Nebrix\Game\GameRepository;
use Nebrix\Game\GameServerSettings;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Network\IpPoolService;
use Nebrix\Repository\CustomerGroupRepository;
use Nebrix\Repository\ProductRepository;
use Nebrix\Security\ValidationException;
use Nebrix\Security\Validator;
use Nebrix\Settings\SettingsRepository;

final class ProductController extends Controller
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly CustomerGroupRepository $groups,
        private readonly SettingsRepository $settings,
        private readonly Connection $db,
        private readonly IpPoolService $ipPools,
        private readonly GameRepository $games,
    ) {
    }

    public function index(Request $request): Response
    {
        $category = $request->string('category');
        $games = $this->games->options();
        $game = ctype_digit($request->string('game')) ? (int) $request->string('game') : 0;
        $filters = [
            'category' => ProductCategory::exists($category) ? $category : '',
            'search' => mb_substr($request->string('search'), 0, 100),
            'active' => in_array($request->string('active'), ['0', '1'], true) ? $request->string('active') : '',
            // Tabs: the catalog (default) or the archive (products in use that were "deleted").
            'archived' => $request->string('archived') === '1' ? '1' : '0',
            // Game servers of one game (e.g. to remove every package of a game that is not offered).
            'game' => isset($games[$game]) ? (string) $game : '',
        ];

        return $this->render($request, 'admin/products/index.twig', [
            'products' => $this->products->all($filters),
            'filters' => $filters,
            'categories' => ProductCategory::labels(),
            'games' => array_map(static fn (array $option): string => $option['name'], $games),
            // Options of the game filter ("+" keeps the numeric IDs as keys; Twig's merge would renumber them).
            'game_options' => $games !== [] ? ['' => 'All'] + array_map(static fn (array $option): string => $option['name'], $games) : [],
            'counts' => $this->products->archiveCounts(),
            // Bulk deletion: "select all" without JavaScript (?select=all ticks every row shown).
            'select_all' => $request->string('select') === 'all',
            'bulk_limit' => \Nebrix\Catalog\ProductRemoval::MAX_BULK,
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $category = $request->string('category');
        if (!ProductCategory::exists($category)) {
            return $this->render($request, 'admin/products/choose_category.twig', ['categories' => ProductCategory::all()]);
        }

        $definition = ProductCategory::get($category);
        $defaults = [];
        foreach ($definition['config'] as $key => $field) {
            $defaults[$key] = $field['default'] ?? null;
        }

        return $this->form($request, null, $category, $defaults);
    }

    public function store(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $category = $request->string('category');
        if (!ProductCategory::exists($category)) {
            throw HttpException::badRequest();
        }

        $id = $this->products->create($this->validated($request, $category, 0) + ['category' => $category]);
        $this->audit($request, 'product.created', 'product', $id);
        $this->flash($request, 'success', 'Product created.');

        return $this->redirect('/admin/products/' . $id . '/edit');
    }

    public function edit(Request $request, int $id): Response
    {
        $product = $this->find($id);

        return $this->form($request, $product, (string) $product['category'], $product['provisioning_config']);
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $product = $this->find($id);
        $data = $this->validated($request, (string) $product['category'], $id);
        if (ProductRepository::isArchived($product)) {
            // An archived product stays inactive until it is restored (Admin → Products → Restore).
            $data['is_active'] = false;
        }
        if (!$this->products->update($id, $data)) {
            // Deleted by someone else while the form was open.
            $this->flash($request, 'error', 'The product no longer exists.');

            return $this->redirect('/admin/products');
        }
        // Price changes do not alter existing services; they keep the price agreed at order time.
        $this->audit($request, 'product.updated', 'product', $id, ['price' => $data['price'], 'active' => $data['is_active']]);
        $this->flash($request, 'success', 'Product saved. Existing services keep their current price.');

        return $this->redirect('/admin/products/' . $id . '/edit');
    }

    /**
     * @param array<string, mixed>|null $product
     * @param array<string, mixed> $config
     */
    private function form(Request $request, ?array $product, string $category, array $config): Response
    {
        $definition = $this->withDynamicOptions(ProductCategory::get($category));
        $integrations = [];
        $types = ProductCategory::integrationTypes($category);
        if ($types !== []) {
            $placeholders = implode(', ', array_fill(0, count($types), '?'));
            foreach ($this->db->fetchAll('SELECT `id`, `name`, `type`, `is_enabled` FROM `nx_integrations` WHERE `type` IN (' . $placeholders . ') ORDER BY `name`', $types) as $row) {
                $integrations[(int) $row['id']] = $row['name'] . (count($types) > 1 ? ' (' . strtoupper((string) $row['type']) . ')' : '') . ((int) $row['is_enabled'] === 1 ? '' : ' (disabled)');
            }
        }

        $currency = $product['currency'] ?? ($this->settings->string('general.default_currency') ?: 'EUR');

        return $this->render($request, 'admin/products/form.twig', [
            'product' => $product,
            'category' => $category,
            'definition' => $definition,
            'config' => $config,
            'integrations' => $integrations,
            'groups' => $this->groups->options(),
            'cycles' => BillingCycle::labels(),
            'currencies' => array_combine($this->settings->list('billing.supported_currencies'), $this->settings->list('billing.supported_currencies')) ?: ['EUR' => 'EUR'],
            'price' => $product !== null ? Money::toDecimal((int) $product['price'], (string) $currency) : '',
            'setup_fee' => $product !== null ? Money::toDecimal((int) $product['setup_fee'], (string) $currency) : '0.00',
            'tax_rate' => $product !== null ? number_format((int) $product['tax_rate_bp'] / 100, 2, '.', '') : '0.00',
            'promo_percent' => $product !== null && (int) ($product['promo_bp'] ?? 0) > 0 ? rtrim(rtrim(number_format((int) $product['promo_bp'] / 100, 2, '.', ''), '0'), '.') : '',
            'promo_starts_at' => $this->toLocalInput($product['promo_starts_at'] ?? null),
            'promo_ends_at' => $this->toLocalInput($product['promo_ends_at'] ?? null),
            // Additional billing cycles: cycle => discount in % (form values).
            'cycle_options' => array_filter(BillingCycle::labels(), static fn (string $cycle): bool => BillingCycle::isRecurring($cycle), ARRAY_FILTER_USE_KEY),
            'cycle_discounts' => array_map(static fn (int $bp): string => rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.'), $product['billing_cycles'] ?? []),
            'offers_cycles' => $category !== ProductCategory::DOMAIN,
            // Game servers: the game the product belongs to (Admin → Games).
            'games' => $category === ProductCategory::MINECRAFT ? array_map(static fn (array $game): string => $game['name'] . ($game['active'] ? '' : ' (inactive)'), $this->games->options()) : null,
            // Locations (data centres) the product is offered in (Admin → Products → Locations).
            'locations_supported' => $product !== null && \Nebrix\Catalog\Location\LocationChoice::supports($category),
            'location_count' => $product !== null ? (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_product_locations` WHERE `product_id` = ? AND `is_active` = 1', [(int) $product['id']]) : 0,
            // Previous lowest price that the website shows next to a running promotion (§ 11 PAngV).
            'reference_price' => $product !== null ? $this->products->lowestPriceBefore((int) $product['id'], (string) ($product['promo_starts_at'] ?? '') !== '' ? (string) $product['promo_starts_at'] : $this->clock()) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, string $category, int $id): array
    {
        $currencies = implode(',', $this->settings->list('billing.supported_currencies') ?: ['EUR']);
        $data = $this->validate($request, [
            'name' => 'required|string|max:150',
            'slug' => 'required|slug|max:160',
            'description' => 'nullable|string|max:5000',
            'features' => 'nullable|string|max:5000',
            'price' => 'required|decimal|min:0',
            'setup_fee' => 'required|decimal|min:0',
            'currency' => 'required|in:' . $currencies,
            'billing_cycle' => 'required|in:' . implode(',', array_keys(BillingCycle::labels())),
            'tax_rate' => 'required|decimal|between:0,100',
            'stock' => 'nullable|int|min:0|max:1000000',
            'is_visible' => 'bool',
            'is_active' => 'bool',
            'auto_provision' => 'bool',
            'integration_id' => 'nullable|int|min:1',
            'customer_group_id' => 'nullable|int|min:1',
            'sort_order' => 'nullable|int|min:-1000|max:1000',
            'upgrade_group' => 'nullable|string|max:50|regex:/^[A-Za-z0-9 ._-]*$/',
            'website_line' => 'nullable|string|max:80|regex:/^[^<>]*$/',
            'promo_percent' => 'nullable|decimal|between:0,90',
            'promo_starts_at' => 'nullable|string|max:20',
            'promo_ends_at' => 'nullable|string|max:20',
        ], ['website_line' => 'Product line on the website', 'promo_percent' => 'Promotion (%)', 'promo_starts_at' => 'Promotion start', 'promo_ends_at' => 'Promotion end']);

        // Promotion: a percentage for orders within a period (always with an end).
        $promoBp = (int) round((float) ($data['promo_percent'] ?? 0) * 100);
        $promoStart = trim((string) ($data['promo_starts_at'] ?? '')) !== '' ? $this->toUtc((string) $data['promo_starts_at']) : null;
        $promoEnd = trim((string) ($data['promo_ends_at'] ?? '')) !== '' ? $this->toUtc((string) $data['promo_ends_at']) : null;
        if ($promoBp > 0) {
            if ($promoEnd === null) {
                throw ValidationException::withMessages(['promo_ends_at' => 'A promotion needs an end.']);
            }
            if (trim((string) ($data['promo_starts_at'] ?? '')) !== '' && $promoStart === null) {
                throw ValidationException::withMessages(['promo_starts_at' => 'Enter a valid date and time.']);
            }
            if ($promoStart !== null && $promoStart >= $promoEnd) {
                throw ValidationException::withMessages(['promo_ends_at' => 'The end must be after the start.']);
            }
        }

        if ($this->products->slugExists((string) $data['slug'], $id)) {
            throw ValidationException::withMessages(['slug' => 'This slug is already used by another product.']);
        }

        $definition = ProductCategory::get($category);
        if ($data['integration_id'] !== null) {
            $type = $this->db->fetchValue('SELECT `type` FROM `nx_integrations` WHERE `id` = ?', [$data['integration_id']]);
            if (!is_string($type) || !in_array($type, ProductCategory::integrationTypes($category), true)) {
                throw ValidationException::withMessages(['integration_id' => 'Choose an integration of the matching type.']);
            }
        }
        if ($data['auto_provision'] && $definition['integration'] !== null && $data['integration_id'] === null) {
            throw ValidationException::withMessages(['integration_id' => 'Automatic provisioning requires an integration.']);
        }
        if ($data['customer_group_id'] !== null && $this->groups->find((int) $data['customer_group_id']) === null) {
            throw ValidationException::withMessages(['customer_group_id' => 'The selected group does not exist.']);
        }

        // Category-specific provisioning configuration (fields prefixed with "config_").
        $configInput = [];
        $configRules = [];
        foreach ($definition['config'] as $key => $field) {
            $configInput[$key] = $request->input('config_' . $key);
            $configRules[$key] = $field['rules'];
        }
        try {
            $config = Validator::validate($configInput, $configRules, array_map(static fn (array $f): string => $f['label'], $definition['config']));
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $key => $messages) {
                $errors['config_' . $key] = $messages;
            }
            throw new ValidationException($errors, Validator::safeInput($request->all()));
        }
        // Select fields only accept offered values (static or loaded from the database).
        foreach ($this->withDynamicOptions($definition)['config'] as $key => $field) {
            $value = $config[$key] ?? null;
            if (isset($field['options']) && $value !== null && $value !== '' && !array_key_exists((string) $value, $field['options'])) {
                throw new ValidationException(['config_' . $key => ['Choose one of the offered options.']], Validator::safeInput($request->all()));
            }
        }

        // Buying auction servers costs money: never without an upper price limit.
        if ($category === ProductCategory::DEDICATED && ($config['mode'] ?? '') === 'market' && trim((string) ($config['market_max_price'] ?? '')) === '') {
            throw new ValidationException(['config_market_max_price' => ['Enter the maximum monthly price for auction servers.']], Validator::safeInput($request->all()));
        }

        $gameId = $category === ProductCategory::MINECRAFT ? $this->validatedGame($request, $config) : null;

        $currency = (string) $data['currency'];
        $billingCycles = $this->billingCycles($request, $category, (string) $data['billing_cycle']);
        $configuratorErrors = ProductConfigurator::configErrors($config, $currency, $category);
        if ($configuratorErrors !== []) {
            throw new ValidationException(array_map(static fn (string $message): array => [$message], array_combine(array_map(static fn (string $key): string => 'config_' . $key, array_keys($configuratorErrors)), $configuratorErrors)), Validator::safeInput($request->all()));
        }

        return [
            'name' => $data['name'],
            'slug' => $data['slug'],
            'description' => $data['description'],
            'features' => $data['features'],
            'price' => Money::parse((string) $data['price'], $currency),
            'setup_fee' => Money::parse((string) $data['setup_fee'], $currency),
            'currency' => $currency,
            'billing_cycle' => $data['billing_cycle'],
            'billing_cycles' => $billingCycles,
            'tax_rate_bp' => (int) round((float) $data['tax_rate'] * 100),
            'stock' => $data['stock'],
            'is_visible' => $data['is_visible'],
            'is_active' => $data['is_active'],
            'auto_provision' => $definition['integration'] !== null && $data['auto_provision'],
            'integration_id' => $data['integration_id'],
            'customer_group_id' => $data['customer_group_id'],
            'sort_order' => $data['sort_order'] ?? 0,
            'upgrade_group' => trim((string) ($data['upgrade_group'] ?? '')) !== '' ? trim((string) $data['upgrade_group']) : null,
            'website_line' => trim((string) ($data['website_line'] ?? '')) !== '' ? trim((string) $data['website_line']) : null,
            'promo_bp' => $promoBp > 0 ? $promoBp : null,
            // The start is stored (now when empty): the previous lowest price is measured from it.
            'promo_starts_at' => $promoBp > 0 ? ($promoStart ?? $this->clock()) : null,
            'promo_ends_at' => $promoBp > 0 ? $promoEnd : null,
            'provisioning_config' => $config,
            'game_id' => $gameId,
        ];
    }

    /**
     * The game of a game server product: it must exist, the product must
     * not be below the game's minimum resources, and an egg must come from
     * the product or the game (products without a game need their own egg).
     *
     * @param array<string, mixed> $config validated provisioning configuration
     */
    private function validatedGame(Request $request, array $config): ?int
    {
        $data = $this->validate($request, ['game_id' => 'nullable|int|min:1'], ['game_id' => 'Game']);
        $game = $data['game_id'] !== null ? $this->games->find((int) $data['game_id']) : null;
        if ($data['game_id'] !== null && $game === null) {
            throw new ValidationException(['game_id' => ['The selected game does not exist.']], Validator::safeInput($request->all()));
        }
        $errors = [];
        if ((int) ($config['egg_id'] ?? 0) <= 0 && (int) ($game['egg_id'] ?? 0) <= 0) {
            $errors['config_egg_id'] = [$game === null ? 'Enter the egg ID or choose a game.' : 'The game has no egg: enter the egg ID here or at the game.'];
        }
        foreach ($game !== null ? GameServerSettings::minimumErrors($game, $config) : [] as $key => $message) {
            $errors['config_' . $key] = [$message];
        }
        if ($errors !== []) {
            throw new ValidationException($errors, Validator::safeInput($request->all()));
        }

        return $game !== null ? (int) $game['id'] : null;
    }

    /**
     * Additional billing cycles of the form (cycle_<cycle> = offered,
     * cycle_<cycle>_discount = discount in %): cycle => basis points.
     * Domains and one-time products have their own cycle only.
     *
     * @return array<string, int>
     */
    private function billingCycles(Request $request, string $category, string $default): array
    {
        if ($category === ProductCategory::DOMAIN || !BillingCycle::isRecurring($default)) {
            return [];
        }
        $cycles = [];
        foreach (array_keys(BillingCycle::labels()) as $cycle) {
            if ($cycle === $default || !BillingCycle::isRecurring($cycle) || $request->input('cycle_' . $cycle) !== '1') {
                continue;
            }
            $data = $this->validate($request, ['cycle_' . $cycle . '_discount' => 'nullable|decimal|between:0,90'], ['cycle_' . $cycle . '_discount' => 'Discount (%)']);
            $cycles[$cycle] = (int) round((float) ($data['cycle_' . $cycle . '_discount'] ?? 0) * 100);
        }

        return $cycles;
    }

    /** A date and time entered in the panel's time zone as UTC database time (null = invalid). */
    private function toUtc(string $local): ?string
    {
        try {
            $time = new \DateTimeImmutable($local, $this->zone());
        } catch (\Exception) {
            return null;
        }

        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function toLocalInput(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }

        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($this->zone())->format('Y-m-d\\TH:i');
    }

    private function clock(): string
    {
        return $this->container->get(\Nebrix\Core\Clock::class)->nowString();
    }

    private function zone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings->string('general.timezone') ?: 'UTC');
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function find(int $id): array
    {
        return $this->products->find($id) ?? throw HttpException::notFound();
    }

    /**
     * Fills select options that come from the database (e.g. IP pools).
     *
     * @param array{label: string, integration: string|null, config: array<string, array<string, mixed>>, options: array<string, array<string, mixed>>} $definition
     * @return array{label: string, integration: string|null, config: array<string, array<string, mixed>>, options: array<string, array<string, mixed>>}
     */
    private function withDynamicOptions(array $definition): array
    {
        foreach ($definition['config'] as $key => $field) {
            if (($field['options_source'] ?? null) === 'ip_pools') {
                $definition['config'][$key]['options'] = $this->ipPools->options(4);
            }
            if (($field['options_source'] ?? null) === 'ip6_pools') {
                $definition['config'][$key]['options'] = $this->ipPools->options(6);
            }
        }

        return $definition;
    }
}
