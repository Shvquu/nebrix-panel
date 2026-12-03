<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Auth\User;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Payment\Stripe\StripeGateway;

/**
 * Onboarding checklist of the dashboard, shown after the first order until
 * every step is done or the customer dismisses it. Completion is detected
 * from the account (no manual ticking):
 *
 *  1. a service is ready (active)
 *  2. an SSH key is stored (only with a VPS/LXC server)
 *  3. two-factor authentication is on
 *  4. a payment method is saved (only while saved payment methods are offered)
 *  5. the notification preferences were saved once
 */
class Onboarding
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly StripeGateway $stripe,
        private readonly DashboardLayout $layout,
    ) {
    }

    /**
     * @param bool $unlessDismissed false when the caller already checked the dismissal (DashboardLayout::preferences())
     * @return array{steps: list<array{key: string, label: string, help: string, url: string, done: bool}>, done: int, total: int}|null null = not shown
     */
    public function forUser(User $user, bool $unlessDismissed = true): ?array
    {
        if ($unlessDismissed && ($this->layout->preferences($user->id)['onboarding_dismissed_at'] ?? null) !== null) {
            return null;
        }
        $services = $this->db->fetchAll("SELECT `category`, `status` FROM `nx_services` WHERE `user_id` = ? AND `status` NOT IN ('terminated', 'cancelled')", [$user->id]);
        if ($services === [] && (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_orders` WHERE `user_id` = ?', [$user->id]) === 0) {
            return null; // before the first order
        }
        $statuses = array_column($services, 'status');
        $categories = array_column($services, 'category');

        $steps = [[
            'key' => 'service',
            'label' => 'Your service is ready',
            'help' => 'We set up your service right after the payment. You will receive an e-mail when it is ready.',
            'url' => '/services',
            'done' => in_array('active', $statuses, true),
        ]];
        if (array_intersect($categories, [ProductCategory::VPS, ProductCategory::LXC]) !== []) {
            $steps[] = [
                'key' => 'ssh_key',
                'label' => 'Add an SSH key',
                'help' => 'Sign in to your servers with a key instead of a password.',
                'url' => '/account/ssh-keys',
                'done' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_ssh_keys` WHERE `user_id` = ?', [$user->id]) > 0,
            ];
        }
        $steps[] = [
            'key' => 'two_factor',
            'label' => 'Enable two-factor authentication',
            'help' => 'Protects your account with a code from an authenticator app.',
            'url' => '/account/two-factor/setup',
            'done' => $user->hasTwoFactor(),
        ];
        if ($this->stripe->savedMethodsEnabled()) {
            $steps[] = [
                'key' => 'payment_method',
                'label' => 'Save a payment method',
                'help' => 'Renewals are paid automatically, so your services keep running.',
                'url' => '/account/payment-methods',
                'done' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_payment_methods` WHERE `user_id` = ? AND `status` = 'active'", [$user->id]) > 0,
            ];
        }
        $steps[] = [
            'key' => 'notifications',
            'label' => 'Choose your notifications',
            'help' => 'Decide which messages you receive by e-mail or on Discord.',
            'url' => '/account/notifications',
            'done' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_notification_preferences` WHERE `user_id` = ?', [$user->id]) > 0,
        ];

        $done = count(array_filter($steps, static fn (array $step): bool => $step['done']));
        if ($done === count($steps)) {
            return null; // everything done: the checklist disappears
        }

        return ['steps' => $steps, 'done' => $done, 'total' => count($steps)];
    }

    public function dismiss(int $userId): void
    {
        $this->layout->forget();
        $now = $this->clock->nowString();
        $this->db->run(
            'INSERT INTO `nx_dashboard_preferences` (`user_id`, `layout`, `onboarding_dismissed_at`, `created_at`, `updated_at`) VALUES (?, NULL, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `onboarding_dismissed_at` = VALUES(`onboarding_dismissed_at`), `updated_at` = VALUES(`updated_at`)',
            [$userId, $now, $now, $now],
        );
    }
}
