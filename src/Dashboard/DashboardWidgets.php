<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Auth\User;
use Nebrix\Billing\CreditService;
use Nebrix\Billing\Money;
use Nebrix\Billing\Tax\TaxService;
use Nebrix\Catalog\BillingCycle;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Customer\SupportPin;
use Nebrix\Database\Connection;
use Nebrix\Discord\DiscordService;
use Nebrix\Marketing\BlogPosts;
use Nebrix\Repository\ProductRepository;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Status\StatusService;

/**
 * Data of the dashboard widgets. Only the widgets the user shows are
 * loaded; every query is scoped to the signed-in user.
 */
class DashboardWidgets
{
    /** @var array<int, array<string, mixed>|null> onboarding of the current page (set by available(), used once by data()) */
    private array $onboardingMemo = [];

    public function __construct(
        private readonly DashboardLayout $layout,
        private readonly ServiceRepository $services,
        private readonly ServiceCards $cards,
        private readonly ProductRepository $products,
        private readonly TaxService $taxes,
        private readonly SupportPin $supportPin,
        private readonly DiscordService $discord,
        private readonly StatusService $status,
        private readonly CreditService $credit,
        private readonly BlogPosts $blog,
        private readonly SettingsRepository $settings,
        private readonly Connection $db,
        private readonly Onboarding $onboarding,
        private readonly UpcomingPayments $upcoming,
    ) {
    }

    /**
     * Widget IDs this installation offers to the user.
     *
     * @return list<string>
     */
    public function available(User $user): array
    {
        // The checklist is evaluated once per page: data() reuses this result.
        $this->onboardingMemo = [$user->id => $this->onboarding->forUser($user)];
        $available = [];
        foreach (array_keys(DashboardLayout::WIDGETS) as $id) {
            $offered = match ($id) {
                'onboarding' => $this->onboardingMemo[$user->id] !== null,
                'tickets' => $this->settings->bool('system.tickets_enabled'),
                'community' => $this->discord->isEnabled() || $this->discord->inviteUrl() !== '' || $this->discord->link($user->id) !== null,
                default => true,
            };
            if ($offered) {
                $available[] = $id;
            }
        }

        return $available;
    }

    /**
     * @return list<array{id: string, label: string, size: string, visible: bool}>
     */
    public function layout(User $user): array
    {
        return $this->layout->forUser($user->id, $this->available($user));
    }

    /**
     * @param list<string> $visible IDs of the shown widgets
     * @return array<string, mixed>
     */
    public function data(User $user, array $visible): array
    {
        $data = [];
        $services = null;
        $active = function () use ($user, &$services): array {
            return $services ??= array_values(array_filter(
                $this->services->forUser($user->id),
                static fn (Service $s): bool => !in_array($s->status, [Service::STATUS_TERMINATED, Service::STATUS_CANCELLED], true),
            ));
        };

        if (in_array('onboarding', $visible, true)) {
            $data['onboarding'] = array_key_exists($user->id, $this->onboardingMemo) ? $this->onboardingMemo[$user->id] : $this->onboarding->forUser($user);
        }
        $this->onboardingMemo = [];

        if (in_array('services', $visible, true)) {
            // Services by portal group; order buttons for the categories that can be ordered.
            $groups = ProductCategory::groups();
            $byGroup = array_fill_keys(array_keys($groups), []);
            foreach ($this->cards->build($active()) as $card) {
                $byGroup[$card['group']][] = $card;
            }
            $orderable = [];
            foreach ($this->products->orderable($user->customerGroupId) as $product) {
                $orderable[ProductCategory::groupOf((string) $product['category'])][(string) $product['category']] = ProductCategory::labels()[(string) $product['category']] ?? (string) $product['category'];
            }
            $data += ['groups' => $groups, 'by_group' => $byGroup, 'orderable' => $orderable];
        }

        if (in_array('payments', $visible, true)) {
            $data['payments'] = $this->upcoming->forUser($user);
            $data['payment_days'] = max(7, min(120, $this->settings->int('dashboard.upcoming_days') ?: UpcomingPayments::DEFAULT_DAYS));
        }

        if (in_array('figures', $visible, true)) {
            $data += [
                'product_count' => count($active()),
                'monthly_costs' => $this->monthlyCosts($user, $active()),
                'support_pin' => $this->supportPin->forUser($user),
            ];
        }

        if (in_array('credit', $visible, true)) {
            $data['credit'] = [
                'enabled' => $this->settings->bool('payments.credit.enabled'),
                'auto_pay' => $this->settings->bool('billing.auto_pay_credit') && $this->settings->bool('payments.credit.enabled') && (int) ($user->attribute('auto_pay_credit') ?? 1) === 1,
                'history' => $this->credit->history($user->id, 3),
            ];
        }

        if (in_array('tickets', $visible, true)) {
            $data['tickets'] = $this->db->fetchAll(
                "SELECT `id`, `subject`, `status`, `updated_at` FROM `nx_tickets` WHERE `user_id` = ? AND `status` <> 'closed' ORDER BY `updated_at` DESC LIMIT 4",
                [$user->id],
            );
            $data['open_tickets'] = (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_tickets` WHERE `user_id` = ? AND `status` <> 'closed'", [$user->id]);
        }

        if (in_array('news', $visible, true)) {
            $overview = $this->status->overview();
            $data['news'] = [
                'state' => $overview['state'],
                'upcoming' => array_slice($overview['upcoming'], 0, 2),
                'posts' => $this->settings->bool('blog.enabled') ? $this->blog->latest(3) : [],
            ];
        }

        if (in_array('community', $visible, true)) {
            $data += [
                'discord_enabled' => $this->discord->isEnabled(),
                'discord' => $this->discord->link($user->id),
                'discord_invite' => $this->discord->inviteUrl(),
            ];
        }

        return $data;
    }

    /**
     * Monthly costs: recurring amounts incl. the customer's VAT, per month.
     *
     * @param list<Service> $services
     */
    private function monthlyCosts(User $user, array $services): int
    {
        $tax = $this->taxes->decide($user);
        $monthly = 0;
        foreach ($services as $service) {
            $months = BillingCycle::months($service->billingCycle);
            if ($months > 0 && in_array($service->status, [Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED], true) && ($service->attributes['cancel_at'] ?? null) === null) {
                $gross = $service->recurringAmount + Money::tax($service->recurringAmount, $tax->rate($service->taxRateBp));
                $monthly += intdiv($gross + intdiv($months, 2), $months);
            }
        }

        return $monthly;
    }
}
