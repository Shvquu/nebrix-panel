<?php

declare(strict_types=1);

namespace Nebrix\Shell;

use Closure;
use Nebrix\Auth\User;
use Nebrix\View\View;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig functions of the interface frame:
 * notifications_unread('customer'|'staff') – unread entries of the signed-in
 * user for the bell badge (0 for guests; never breaks a page),
 * cart_count() – items in the signed-in customer's cart (top bar badge),
 * customer_nav() / admin_nav() – the navigation groups of the sidebar, the
 * "Order" menu and the profile menu (conditions already evaluated, active
 * entry marked). Registered by View; the counters are set in config/container.php.
 */
final class ShellTwigExtension extends AbstractExtension
{
    /**
     * @param Closure(int, string): int $unread unread entries of a user and area
     * @param Closure(int): int $cartCount items in a user's cart
     */
    public function __construct(
        private readonly View $view,
        private readonly Closure $unread,
        private readonly Closure $cartCount,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('notifications_unread', $this->unread(...)),
            new TwigFunction('cart_count', $this->cartCount(...)),
            new TwigFunction('customer_nav', fn (): array => $this->groups(CustomerNavigation::class)),
            new TwigFunction('admin_nav', fn (): array => $this->groups(AdminNavigation::class)),
        ];
    }

    private function unread(string $audience): int
    {
        $user = $this->user();

        return $user !== null ? ($this->unread)($user->id, $audience) : 0;
    }

    private function cartCount(): int
    {
        $user = $this->user();

        return $user !== null ? ($this->cartCount)($user->id) : 0;
    }

    /**
     * @param class-string<Navigation> $class
     * @return list<array{key: string, label: string, placement: string, items: list<array{label: string, href: string, icon: string, active: bool}>}>
     */
    private function groups(string $class): array
    {
        $request = $this->view->currentRequest();
        $user = $this->user();
        $navigation = new $class(
            fn (string $key): mixed => $this->view->settings()->get($key),
            fn (string $permission): bool => $user !== null && $this->view->gate()->allows($user, $permission),
        );

        return $navigation->groups($request?->path() ?? '/', $request?->allQuery() ?? []);
    }

    private function user(): ?User
    {
        $user = $this->view->currentRequest()?->attribute('user');

        return $user instanceof User ? $user : null;
    }
}
