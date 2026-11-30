<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Security\ValidationException;

/**
 * Validates the server software a customer chose for a game server
 * (order option "server_software" = variant ID) against the variants the
 * product offers – never trusting the browser: unknown, inactive,
 * unavailable variants and variants of another game or panel are
 * refused, as is a variant that needs more memory than the server gets.
 * Without a choice the default variant (that fits the memory) is used.
 */
class VariantChoice
{
    public function __construct(
        private readonly GameVariantRepository $variants,
    ) {
    }

    /**
     * Variants the product offers (memory not yet considered).
     *
     * @param array<string, mixed> $product
     * @return list<array<string, mixed>>
     */
    public function offered(array $product): array
    {
        if (($product['game_id'] ?? null) === null) {
            return [];
        }

        return VariantOffer::forProduct($product, $this->variants->active((int) $product['game_id']));
    }

    /**
     * The variant of an order line, or null when the product offers none.
     *
     * @param array<string, mixed> $product
     * @param mixed $requested the customer's choice (variant ID) or null/'' for the default
     * @param int $memoryMb memory the server gets (package or configurator choice)
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    public function resolve(array $product, mixed $requested, int $memoryMb): ?array
    {
        $offered = $this->offered($product);
        $chosen = $requested === null || $requested === '' ? null : $requested;
        if ($offered === []) {
            if ($chosen !== null) {
                throw ValidationException::withMessages(['server_software' => 'Choose one of the offered server software variants.']);
            }

            return null;
        }
        $fitting = VariantOffer::withMemory($offered, $memoryMb);
        if ($chosen === null) {
            $default = VariantOffer::default($offered);
            if ($default !== null && in_array($default, $fitting, true)) {
                return $default;
            }

            return VariantOffer::default($fitting) ?? throw ValidationException::withMessages(['server_software' => 'This server software needs more memory than this package has.']);
        }
        $id = is_int($chosen) || (is_string($chosen) && preg_match('/^\d{1,10}$/', $chosen) === 1) ? (int) $chosen : 0;
        foreach ($offered as $variant) {
            if ((int) $variant['id'] === $id) {
                if (!in_array($variant, $fitting, true)) {
                    throw ValidationException::withMessages(['server_software' => 'This server software needs more memory than this package has.']);
                }

                return $variant;
            }
        }

        throw ValidationException::withMessages(['server_software' => 'Choose one of the offered server software variants.']);
    }
}
