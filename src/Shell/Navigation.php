<?php

declare(strict_types=1);

namespace Nebrix\Shell;

use Closure;

/**
 * Base of the navigation definitions of the customer area and the
 * administration (rendered by partials/ui/sidebar.twig and the top bar).
 * A definition is a list of groups; each group has a key, an English
 * label (translated in the template), a placement (sidebar | topbar | menu)
 * and items with label, href, icon, an optional condition and a matching
 * rule for the active state. Conditions are evaluated here, so templates
 * only loop.
 */
abstract class Navigation
{
    public const PLACEMENT_SIDEBAR = 'sidebar';
    public const PLACEMENT_TOPBAR = 'topbar';
    public const PLACEMENT_MENU = 'menu';

    /**
     * @param Closure(string): mixed $setting value of a setting key
     * @param Closure(string): bool $can whether the signed-in user holds a permission
     */
    public function __construct(
        protected readonly Closure $setting,
        protected readonly Closure $can,
    ) {
    }

    /**
     * Groups with their visible items for the current page.
     *
     * @param array<string, mixed> $query
     * @return list<array{key: string, label: string, placement: string, items: list<array{label: string, href: string, icon: string, active: bool}>}>
     */
    public function groups(string $path, array $query = []): array
    {
        $groups = [];
        foreach ($this->definition() as $group) {
            if (($group['when'] ?? true) === false) {
                continue;
            }
            $items = [];
            foreach ($group['items'] as $item) {
                if (($item['when'] ?? true) === false) {
                    continue;
                }
                $items[] = [
                    'label' => $item['label'],
                    'href' => $item['href'],
                    'icon' => $item['icon'],
                    'active' => $this->isActive($item, $path, $query),
                ];
            }
            if ($items === []) {
                continue;
            }
            $groups[] = ['key' => $group['key'], 'label' => $group['label'], 'placement' => $group['placement'] ?? self::PLACEMENT_SIDEBAR, 'items' => $items];
        }

        return $groups;
    }

    /**
     * Every href the navigation can show (all conditions true) – used by the
     * regression test that guards "no removed features".
     *
     * @return list<string>
     */
    public function allHrefs(): array
    {
        $hrefs = [];
        foreach ($this->definition() as $group) {
            foreach ($group['items'] as $item) {
                $hrefs[] = $item['href'];
            }
        }

        return array_values(array_unique($hrefs));
    }

    /**
     * @return list<array{key: string, label: string, placement?: string, when?: bool, items: list<array{label: string, href: string, icon: string, when?: bool, match?: string|array<string, string>}>}>
     */
    abstract protected function definition(): array;

    protected function setting(string $key): bool
    {
        return (bool) ($this->setting)($key);
    }

    protected function can(string $permission): bool
    {
        return ($this->can)($permission);
    }

    /**
     * match: 'prefix' (default – the path or a sub-path), 'exact', 'none'
     * (never highlighted, e.g. anchors) or ['query' => 'key=value'] for
     * store groups.
     *
     * @param array{href: string, match?: string|array<string, string>} $item
     * @param array<string, mixed> $query
     */
    private function isActive(array $item, string $path, array $query): bool
    {
        $match = $item['match'] ?? 'prefix';
        $href = (string) strtok($item['href'], '?#');
        if (is_array($match)) {
            [$key, $value] = explode('=', $match['query'], 2);

            return $path === $href && ($query[$key] ?? null) === $value;
        }

        return match ($match) {
            'exact' => $path === $href,
            'none' => false,
            default => $path === $href || str_starts_with($path, rtrim($href, '/') . '/'),
        };
    }
}
