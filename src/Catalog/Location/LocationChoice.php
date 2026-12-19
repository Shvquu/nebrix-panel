<?php

declare(strict_types=1);

namespace Nebrix\Catalog\Location;

use Nebrix\Catalog\ProductCategory;
use Nebrix\Security\ValidationException;

/**
 * The location (data centre) of an order line – never trusting the
 * browser: only a location the product offers (assignment and location
 * active) is accepted. Products without locations are ordered as before.
 *
 * A location can use another integration than the product (e.g. a
 * Proxmox cluster in Finland) and override the placement values of the
 * product's provisioning configuration (PLACEMENT_KEYS): the "effective
 * product" of a location is what prechecks and provisioning see.
 */
class LocationChoice
{
    /**
     * Configuration values a location may override per category: where a
     * service is created – never its resources or prices.
     */
    public const PLACEMENT_KEYS = [
        ProductCategory::VPS => ['node', 'storage', 'template_vmid', 'bridge', 'ip_pool_id', 'ip6_pool_id', 'backup_storage'],
        ProductCategory::LXC => ['node', 'storage', 'ostemplate', 'bridge', 'ip_pool_id', 'ip6_pool_id', 'backup_storage'],
        ProductCategory::DEDICATED => ['location'],
        ProductCategory::WEBHOSTING => ['plan'],
        ProductCategory::MINECRAFT => ['location_id'],
        ProductCategory::TEAMSPEAK => [],
        ProductCategory::NEXTCLOUD => ['group'],
        ProductCategory::MAIL => [],
    ];

    public function __construct(
        private readonly LocationRepository $locations,
    ) {
    }

    /** Whether products of the category can have locations (domains cannot). */
    public static function supports(string $category): bool
    {
        return array_key_exists($category, self::PLACEMENT_KEYS);
    }

    /**
     * Locations the product can be ordered in.
     *
     * @param array<string, mixed> $product
     * @return list<array<string, mixed>>
     */
    public function offered(array $product): array
    {
        if (!self::supports((string) ($product['category'] ?? '')) || !isset($product['id'])) {
            return [];
        }

        return $this->locations->forProduct((int) $product['id'], true);
    }

    /**
     * The location of an order line, or null when the product offers none.
     * Without a choice the first location (sort order) is used.
     *
     * @param array<string, mixed> $product
     * @param mixed $requested the customer's choice (location ID) or null/''
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    public function resolve(array $product, mixed $requested): ?array
    {
        $offered = $this->offered($product);
        $chosen = $requested === null || $requested === '' ? null : $requested;
        if ($offered === []) {
            if ($chosen !== null) {
                throw ValidationException::withMessages(['location' => 'Choose one of the offered locations.']);
            }

            return null;
        }
        if ($chosen === null) {
            return $offered[0];
        }
        $id = is_int($chosen) || (is_string($chosen) && preg_match('/^\d{1,10}$/', $chosen) === 1) ? (int) $chosen : 0;
        foreach ($offered as $location) {
            if ((int) $location['id'] === $id) {
                return $location;
            }
        }

        throw ValidationException::withMessages(['location' => 'Choose one of the offered locations.']);
    }

    /**
     * The product as it is provisioned in a location: the location's
     * integration (if it has one) and its placement values over the
     * product's configuration.
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed>|null $location an offered location (resolve())
     * @return array<string, mixed>
     */
    public static function effectiveProduct(array $product, ?array $location): array
    {
        if ($location === null) {
            return $product;
        }
        if (($location['offer_integration_id'] ?? null) !== null) {
            $product['integration_id'] = (int) $location['offer_integration_id'];
        }
        $config = is_array($product['provisioning_config'] ?? null) ? $product['provisioning_config'] : [];
        $overrides = is_array($location['offer_config'] ?? null) ? $location['offer_config'] : [];
        foreach (self::PLACEMENT_KEYS[(string) ($product['category'] ?? '')] ?? [] as $key) {
            if (array_key_exists($key, $overrides) && $overrides[$key] !== null && $overrides[$key] !== '') {
                $config[$key] = $overrides[$key];
            }
        }
        $product['provisioning_config'] = $config;

        return $product;
    }

    /**
     * The name of a location in a language, e.g. "Helsinki (Finnland)".
     *
     * @param array<string, mixed> $location
     */
    public static function label(\Nebrix\View\Translator $translator, string $language, array $location): string
    {
        return sprintf('%s (%s)', (string) $location['name'], $translator->translateTo($language, Countries::name((string) $location['country'])));
    }
}
