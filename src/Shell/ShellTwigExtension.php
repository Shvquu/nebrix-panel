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
 * user for the bell badge (0 for guests; never breaks a page).
 */
final class ShellTwigExtension extends AbstractExtension
{
    /** @param Closure(): InAppNotifications $notifications resolved on first use */
    public function __construct(
        private readonly View $view,
        private readonly Closure $notifications,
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

        return $user instanceof User ? ($this->notifications)()->unreadBadge($user->id, $audience) : 0;
    }
}
