<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Catalog\ProductCategory;
use Nebrix\Service\Service;

/**
 * The service categories of the customer portal as the dashboard shows
 * them (category tiles) and the service list filters them
 * (/services?category=<key>): dedicated servers, VPS/KVM (incl. LXC
 * containers), game servers, webhosting, domains, TeamSpeak and
 * "additional services" (Nextcloud and every category without a tile of
 * its own). Texts are translation keys.
 */
final class ServiceCategories
{
    public const MORE = 'more';

    /** Tile key => label, one-line description, icon (macros/icons.twig) and the product categories it contains. */
    public const TILES = [
        'dedicated' => ['label' => 'Dedicated servers', 'text' => 'Your own hardware, exclusively for you', 'icon' => 'hard-drive', 'categories' => [ProductCategory::DEDICATED]],
        'vps' => ['label' => 'VPS / KVM', 'text' => 'Virtual servers and containers', 'icon' => 'server', 'categories' => [ProductCategory::VPS, ProductCategory::LXC]],
        'gameserver' => ['label' => 'Minecraft game servers', 'text' => 'Game servers for you and your friends', 'icon' => 'gamepad-2', 'categories' => [ProductCategory::MINECRAFT]],
        'webhosting' => ['label' => 'Webhosting', 'text' => 'Space for your websites', 'icon' => 'cloud', 'categories' => [ProductCategory::WEBHOSTING]],
        'mail' => ['label' => 'E-mail hosting', 'text' => 'Mailboxes with your own domain', 'icon' => 'mail', 'categories' => [ProductCategory::MAIL]],
        'domain' => ['label' => 'Domains', 'text' => 'Your names on the internet', 'icon' => 'globe', 'categories' => [ProductCategory::DOMAIN]],
        'teamspeak' => ['label' => 'TeamSpeak servers', 'text' => 'Voice servers for your community', 'icon' => 'headphones', 'categories' => [ProductCategory::TEAMSPEAK]],
        self::MORE => ['label' => 'Additional services', 'text' => 'Storage and other services', 'icon' => 'layout-grid', 'categories' => [ProductCategory::NEXTCLOUD]],
    ];

    /** The tile a product category belongs to ("more" for categories without a tile of their own). */
    public static function keyOf(string $category): string
    {
        foreach (self::TILES as $key => $tile) {
            if (in_array($category, $tile['categories'], true)) {
                return $key;
            }
        }

        return self::MORE;
    }

    public static function exists(string $key): bool
    {
        return isset(self::TILES[$key]);
    }

    /**
     * The tiles of the dashboard: every category the customer has active
     * products in or may order something from; the others are left out.
     *
     * @param list<Service> $services own and shared services (active ones are counted)
     * @param list<array<string, mixed>> $orderable products the customer may order
     * @return list<array{key: string, label: string, text: string, icon: string, count: int, href: string, order: string|null}>
     */
    public static function tiles(array $services, array $orderable, bool $canOrder): array
    {
        $counts = array_fill_keys(array_keys(self::TILES), 0);
        $seen = [];
        foreach ($services as $service) {
            if (isset($seen[$service->id]) || $service->status !== Service::STATUS_ACTIVE) {
                continue;
            }
            $seen[$service->id] = true;
            $counts[self::keyOf($service->category)]++;
        }
        $order = [];
        if ($canOrder) {
            foreach ($orderable as $product) {
                $order[self::keyOf((string) $product['category'])] ??= '/store?category=' . rawurlencode((string) $product['category']);
            }
        }

        $tiles = [];
        foreach (self::TILES as $key => $tile) {
            if ($counts[$key] === 0 && !isset($order[$key])) {
                continue;
            }
            $tiles[] = [
                'key' => $key,
                'label' => $tile['label'],
                'text' => $tile['text'],
                'icon' => $tile['icon'],
                'count' => $counts[$key],
                'href' => '/services?category=' . $key,
                'order' => $order[$key] ?? null,
            ];
        }

        return $tiles;
    }
}
