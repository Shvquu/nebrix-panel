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
 * user for the bell badge (0 for guests; never breaks a page). Registered by
 * View; the counter is set in config/container.php.
 */
final class ShellTwigExtension extends AbstractExtension
{
    /** @param Closure(int, string): int $unread unread entries of a user and area */
    public function __construct(
        private readonly View $view,
        private readonly Closure $unread,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('notifications_unread', $this->unread(...)),
        ];
    }

    private function unread(string $audience): int
    {
        $user = $this->view->currentRequest()?->attribute('user');

        return $user instanceof User ? ($this->unread)($user->id, $audience) : 0;
    }
}
