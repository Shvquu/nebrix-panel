<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Catalog\Location\Countries;
use Nebrix\Catalog\Location\LocationChoice;
use Nebrix\Catalog\Location\LocationRepository;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Database\Connection;
use Nebrix\Http\Controller;
use Nebrix\Http\HttpException;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Network\IpPoolService;
use Nebrix\Repository\ProductRepository;
use Nebrix\Security\ValidationException;
use Nebrix\Security\Validator;
use Nebrix\Catalog\Location\PterodactylLocationSync;
use Nebrix\Settings\SettingsRepository;
use Nebrix\View\Translator;

/**
 * Admin → Locations: the data centres the shop offers, and per product the
 * locations it can be ordered in (DOCUMENTATION/LOCATIONS.md).
 * Viewing needs products.view, every change products.manage.
 */
final class LocationController extends Controller
{
    public function __construct(
        private readonly LocationRepository $locations,
        private readonly ProductRepository $products,
        private readonly Connection $db,
        private readonly IpPoolService $ipPools,
        private readonly PterodactylLocationSync $pterodactylSync,
        private readonly SettingsRepository $settings,
        private readonly Translator $translator,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->locationsPage($request, null);
    }

    public function edit(Request $request, int $id): Response
    {
        return $this->locationsPage($request, $this->find($id));
    }

    public function store(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $id = $this->locations->create($this->validated($request, 0));
        $this->audit($request, 'location.created', 'location', $id);
        $this->flash($request, 'success', 'Location created. Assign it to products on their location page.');

        return $this->redirect('/admin/locations');
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $this->find($id);
        $data = $this->validated($request, $id);
        $this->locations->update($id, $data);
        $this->audit($request, 'location.updated', 'location', $id, ['active' => $data['is_active']]);
        $this->flash($request, 'success', 'Location saved. Orders and services keep the name they were ordered with.');

        return $this->redirect('/admin/locations');
    }

    public function delete(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $this->find($id);
        if ($this->locations->inUse($id)) {
            $this->flash($request, 'error', 'Products still offer this location. Remove it from the products first or deactivate it.');

            return $this->redirect('/admin/locations');
        }
        $this->locations->delete($id);
        $this->audit($request, 'location.deleted', 'location', $id);
        $this->flash($request, 'success', 'Location deleted. Orders and services keep its name.');

        return $this->redirect('/admin/locations');
    }

    /** Admin → Products → product → Locations. */
    public function product(Request $request, int $id): Response
    {
        $product = $this->products->find($id) ?? throw HttpException::notFound();
        $category = (string) $product['category'];
        $offers = [];
        foreach ($this->locations->forProduct($id, false) as $offer) {
            $offers[(int) $offer['id']] = $offer;
        }

        return $this->render($request, 'admin/locations/product.twig', [
            'product' => $product,
            'supported' => LocationChoice::supports($category),
            'locations' => $this->locations->all(),
            'offers' => $offers,
            'ordered' => $this->orderedLocations($id),
            'fields' => $this->placementFields($category),
            'integrations' => $this->integrationOptions($category),
            'countries' => Countries::NAMES,
            'pterodactyl_auto' => $category === ProductCategory::MINECRAFT && $this->pterodactylSync->enabled() && ($product['integration_id'] ?? null) !== null
                ? $this->pterodactylSync->isAutomatic($id) : null,
        ]);
    }

    public function saveProduct(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $product = $this->products->find($id) ?? throw HttpException::notFound();
        $category = (string) $product['category'];
        if (!LocationChoice::supports($category)) {
            throw HttpException::badRequest();
        }
        $offered = $request->input('offered');
        $offered = is_array($offered) ? $offered : [];
        $integrations = $request->input('integration');
        $integrations = is_array($integrations) ? $integrations : [];
        $sorts = $request->input('sort');
        $sorts = is_array($sorts) ? $sorts : [];
        $values = $request->input('placement');
        $values = is_array($values) ? $values : [];
        $fields = $this->placementFields($category);
        $allowedIntegrations = $this->integrationOptions($category);
        $existing = [];
        foreach ($this->locations->forProduct($id, false) as $offer) {
            $existing[(int) $offer['id']] = $offer;
        }
        $ordered = $this->orderedLocations($id);

        $result = [];
        foreach ($this->locations->all() as $location) {
            $locationId = (int) $location['id'];
            $isOffered = ($offered[$locationId] ?? null) === '1';
            if (!$isOffered && !isset($ordered[$locationId])) {
                continue; // not offered and never ordered: the assignment is removed
            }
            if (!$isOffered) {
                // Ordered before: kept for provisioning and package changes, but no longer offered.
                $result[] = [
                    'location_id' => $locationId,
                    'integration_id' => isset($existing[$locationId]['offer_integration_id']) ? (int) $existing[$locationId]['offer_integration_id'] : null,
                    'config' => $existing[$locationId]['offer_config'] ?? [],
                    'is_active' => false,
                    'sort_order' => (int) ($existing[$locationId]['offer_sort'] ?? 0),
                ];
                continue;
            }
            $integration = $integrations[$locationId] ?? '';
            $integrationId = null;
            if (is_string($integration) && $integration !== '') {
                if (!ctype_digit($integration) || !isset($allowedIntegrations[(int) $integration])) {
                    throw ValidationException::withMessages(['integration_' . $locationId => 'Choose an integration of the matching type.']);
                }
                $integrationId = (int) $integration;
                // Server software (eggs) of a game belongs to the product's panel.
                if (($product['game_id'] ?? null) !== null && $integrationId !== (int) ($product['integration_id'] ?? 0)) {
                    throw ValidationException::withMessages(['integration_' . $locationId => 'Game server packages use the panel of the product in every location. Set the location ID of another node instead, or create a separate product for another panel.']);
                }
            }
            $config = [];
            $input = is_array($values[$locationId] ?? null) ? $values[$locationId] : [];
            foreach ($fields as $key => $field) {
                $value = $input[$key] ?? null;
                if (!is_string($value) || trim($value) === '') {
                    continue;
                }
                try {
                    $valid = Validator::validate([$key => trim($value)], [$key => str_replace('required', 'nullable', (string) $field['rules'])], [$key => (string) $field['label']]);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['placement_' . $locationId . '_' . $key => $exception->errors()[$key][0] ?? 'Invalid value.']);
                }
                if (isset($field['options']) && !array_key_exists((string) $valid[$key], $field['options'])) {
                    throw ValidationException::withMessages(['placement_' . $locationId . '_' . $key => 'Choose one of the offered options.']);
                }
                $config[$key] = $valid[$key];
            }
            $sort = $sorts[$locationId] ?? '0';
            $result[] = [
                'location_id' => $locationId,
                'integration_id' => $integrationId,
                'config' => $config,
                'is_active' => true,
                'sort_order' => is_string($sort) && preg_match('/^-?\d{1,4}$/', $sort) === 1 ? (int) $sort : 0,
            ];
        }
        $this->locations->saveForProduct($id, $result);
        $this->audit($request, 'product.locations_updated', 'product', $id, ['locations' => array_values(array_map(static fn (array $offer): int => $offer['location_id'], array_filter($result, static fn (array $offer): bool => $offer['is_active'])))]);
        $this->flash($request, 'success', 'Locations of the product saved.');

        return $this->redirect('/admin/products/' . $id . '/locations');
    }

    /**
     * Switches the takeover of Pterodactyl locations on or off and
     * synchronises at once ("Synchronise now" posts enabled=1 as well).
     */
    public function pterodactyl(Request $request): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $enabled = $request->input('enabled') === '1';
        if ($enabled !== $this->pterodactylSync->enabled()) {
            $this->settings->set(PterodactylLocationSync::SETTING, $enabled, $this->user($request)->id);
            $this->audit($request, 'locations.pterodactyl_sync', 'settings', PterodactylLocationSync::SETTING, ['enabled' => $enabled]);
        }
        if (!$enabled) {
            $this->flash($request, 'success', 'Game server locations are no longer taken over from Pterodactyl. Offers already created stay until you change them.');

            return $this->redirect('/admin/locations');
        }
        $result = $this->pterodactylSync->run();
        $this->audit($request, 'locations.pterodactyl_synced', 'settings', PterodactylLocationSync::SETTING, ['created' => $result['created'], 'offered' => $result['offered'], 'withdrawn' => $result['withdrawn']]);
        if ($result['errors'] !== []) {
            $this->flash($request, 'error', $this->translator->translate('Pterodactyl could not be reached: :error', ['error' => implode(' · ', $result['errors'])]));
        }
        if ($result['panels'] > 0 || $result['errors'] === []) {
            $this->flash($request, 'success', $this->translator->translate(':panels panel(s) synchronised: :created new location(s), :offered offer(s) added, :withdrawn withdrawn.', [
                'panels' => $result['panels'], 'created' => $result['created'], 'offered' => $result['offered'], 'withdrawn' => $result['withdrawn'],
            ]));
        }

        return $this->redirect('/admin/locations');
    }

    /** Puts a game server product back under the Pterodactyl synchronisation. */
    public function automatic(Request $request, int $id): Response
    {
        $this->authorize($request, Permission::PRODUCTS_MANAGE);
        $product = $this->products->find($id) ?? throw HttpException::notFound();
        if ((string) $product['category'] !== ProductCategory::MINECRAFT || !$this->pterodactylSync->enabled()) {
            throw HttpException::badRequest();
        }
        try {
            $this->pterodactylSync->resumeAutomatic($id);
        } catch (\Throwable $exception) {
            $this->flash($request, 'error', $this->translator->translate('Pterodactyl could not be reached: :error', ['error' => mb_substr($exception->getMessage(), 0, 200)]));

            return $this->redirect('/admin/products/' . $id . '/locations');
        }
        $this->audit($request, 'product.locations_automatic', 'product', $id);
        $this->flash($request, 'success', 'The locations of this product are taken over from Pterodactyl again.');

        return $this->redirect('/admin/products/' . $id . '/locations');
    }

    /** @param array<string, mixed>|null $editing */
    private function locationsPage(Request $request, ?array $editing): Response
    {
        return $this->render($request, 'admin/locations/index.twig', [
            'locations' => $this->locations->all(),
            'editing' => $editing,
            'countries' => Countries::options(),
            'pterodactyl_sync' => $this->pterodactylSync->enabled(),
            'pterodactyl_panels' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_integrations` WHERE `type` = 'pterodactyl' AND `is_enabled` = 1"),
        ]);
    }

    /**
     * @return array{code: string, name: string, city: ?string, country: string, description: ?string, is_active: bool, sort_order: int}
     */
    private function validated(Request $request, int $id): array
    {
        $data = $this->validate($request, [
            'code' => 'required|string|max:40|regex:/^[a-z0-9][a-z0-9-]*$/',
            'name' => 'required|string|max:100|regex:/^[^<>]*$/',
            'city' => 'nullable|string|max:100|regex:/^[^<>]*$/',
            'country' => 'required|string|max:2',
            'description' => 'nullable|string|max:500',
            'is_active' => 'bool',
            'sort_order' => 'nullable|int|min:-1000|max:1000',
        ], ['code' => 'Code', 'country' => 'Country']);
        if (!Countries::exists((string) $data['country'])) {
            throw ValidationException::withMessages(['country' => 'Choose a country from the list.']);
        }
        if ($this->locations->codeExists((string) $data['code'], $id)) {
            throw ValidationException::withMessages(['code' => 'Another location already uses this code.']);
        }

        return [
            'code' => (string) $data['code'],
            'name' => (string) $data['name'],
            'city' => $data['city'] !== null && trim((string) $data['city']) !== '' ? trim((string) $data['city']) : null,
            'country' => (string) $data['country'],
            'description' => $data['description'] !== null && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
            'is_active' => (bool) $data['is_active'],
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ];
    }

    /**
     * Configuration fields a location may override for the category
     * (definitions of the product form, with the offered IP pools).
     *
     * @return array<string, array<string, mixed>>
     */
    private function placementFields(string $category): array
    {
        $config = ProductCategory::get($category)['config'];
        $fields = [];
        foreach (LocationChoice::PLACEMENT_KEYS[$category] ?? [] as $key) {
            if (!isset($config[$key])) {
                continue;
            }
            $field = $config[$key];
            if (($field['options_source'] ?? null) === 'ip_pools') {
                $field['options'] = $this->ipPools->options(4);
            }
            if (($field['options_source'] ?? null) === 'ip6_pools') {
                $field['options'] = $this->ipPools->options(6);
            }
            $fields[$key] = $field;
        }

        return $fields;
    }

    /**
     * Integrations of the category's type (ID => name).
     *
     * @return array<int, string>
     */
    private function integrationOptions(string $category): array
    {
        $types = ProductCategory::integrationTypes($category);
        if ($types === []) {
            return [];
        }
        $options = [];
        foreach ($this->db->fetchAll('SELECT `id`, `name`, `is_enabled` FROM `nx_integrations` WHERE `type` IN (' . implode(', ', array_fill(0, count($types), '?')) . ') ORDER BY `name`', $types) as $row) {
            $options[(int) $row['id']] = (string) $row['name'] . ((int) $row['is_enabled'] === 1 ? '' : ' (disabled)');
        }

        return $options;
    }

    /**
     * Locations of the product that were ordered (they are kept when no longer offered).
     *
     * @return array<int, true>
     */
    private function orderedLocations(int $productId): array
    {
        $ids = [];
        foreach ($this->db->fetchAll('SELECT DISTINCT `location_id` FROM `nx_order_items` WHERE `product_id` = ? AND `location_id` IS NOT NULL
                UNION SELECT DISTINCT `location_id` FROM `nx_services` WHERE `product_id` = ? AND `location_id` IS NOT NULL', [$productId, $productId]) as $row) {
            $ids[(int) $row['location_id']] = true;
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function find(int $id): array
    {
        return $this->locations->find($id) ?? throw HttpException::notFound();
    }
}
