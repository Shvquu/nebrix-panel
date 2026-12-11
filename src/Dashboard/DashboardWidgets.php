<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Account\TeamService;
use Nebrix\Auth\User;
use Nebrix\Billing\Money;
use Nebrix\Billing\Tax\TaxService;
use Nebrix\Catalog\BillingCycle;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Database\Connection;
use Nebrix\Discord\DiscordService;
use Nebrix\Marketing\BlogPosts;
use Nebrix\Repository\CustomerGroupRepository;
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
    /** Cards of the services overview; the rest is one click away on /services. */
    public const SERVICE_CARDS = 6;

    /** Rows per tab of the finance card. */
    public const FINANCE_ROWS = 4;

    /** @var array<int, array<string, mixed>|null> onboarding of the current page (set by available(), used once by data()) */
    private array $onboardingMemo = [];

    public function __construct(
        private readonly DashboardLayout $layout,
        private readonly ServiceRepository $services,
        private readonly ServiceCards $cards,
        private readonly ProductRepository $products,
        private readonly TaxService $taxes,
        private readonly DiscordService $discord,
        private readonly StatusService $status,
        private readonly BlogPosts $blog,
        private readonly SettingsRepository $settings,
        private readonly Connection $db,
        private readonly \Nebrix\Core\Clock $clock,
        private readonly Onboarding $onboarding,
        private readonly UpcomingPayments $upcoming,
        private readonly TeamService $team,
        private readonly CustomerGroupRepository $groups,
        private readonly \Nebrix\Billing\TransactionRepository $transactions,
        private readonly \Nebrix\Payment\PaymentMethodRepository $methods,
        private readonly \Nebrix\Payment\Stripe\StripeGateway $stripe,
        private readonly ActivityFeed $activity,
        private readonly \Nebrix\Community\WhatsAppCommunity $whatsapp,
    ) {
    }

    /**
     * Widget IDs this installation offers to the user.
     *
     * @return list<string>
     */
    public function available(User $user): array
    {
        // The preferences row is read once per page (layout and dismissed checklist); the checklist is evaluated once, data() reuses it.
        $dismissed = ($this->layout->preferences($user->id)['onboarding_dismissed_at'] ?? null) !== null;
        $this->onboardingMemo = [$user->id => $dismissed ? null : $this->onboarding->forUser($user, false)];
        $available = [];
        foreach (array_keys(DashboardLayout::WIDGETS) as $id) {
            $offered = match ($id) {
                'onboarding' => $this->onboardingMemo[$user->id] !== null,
                'tickets' => $this->settings->bool('system.tickets_enabled'),
                'community' => $this->discord->isEnabled() || $this->discord->inviteUrl() !== '' || $this->discord->link($user->id) !== null,
                'whatsapp' => $this->whatsapp->shownOn('dashboard'),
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
        // Services other accounts share with the user (team access), loaded once for the KPI row and the services widget.
        $sharedMemo = null;
        $shared = function () use ($user, &$sharedMemo): array {
            // Like the own ones: services that have ended are not part of the dashboard.
            return $sharedMemo ??= array_values(array_filter(
                $this->team->sharedServices($user),
                static fn (array $entry): bool => !in_array($entry['service']->status, [Service::STATUS_TERMINATED, Service::STATUS_CANCELLED], true),
            ));
        };
        $ticketMemo = null;
        $ticketCounts = function () use ($user, &$ticketMemo): array {
            if ($ticketMemo === null) {
                $ticketMemo = ['open' => 0, 'answered' => 0, 'customer_reply' => 0];
                foreach ($this->db->fetchAll("SELECT `status`, COUNT(*) AS n FROM `nx_tickets` WHERE `user_id` = ? AND `status` <> 'closed' GROUP BY `status`", [$user->id]) as $row) {
                    $ticketMemo[(string) $row['status']] = (int) $row['n'];
                }
            }

            return $ticketMemo;
        };

        // Products the customer may order (quick actions, category grid, order buttons of the services widget).
        $orderableMemo = null;
        $orderable = function () use ($user, &$orderableMemo): array {
            return $orderableMemo ??= $this->products->orderable($user->customerGroupId);
        };
        $canOrderMemo = null;
        $canOrder = function () use ($user, &$canOrderMemo): bool {
            if ($canOrderMemo === null) {
                $group = $user->customerGroupId !== null ? $this->groups->find($user->customerGroupId) : null;
                $canOrderMemo = $group === null || (bool) $group['can_order'];
            }

            return $canOrderMemo;
        };

        // Open invoices: the overdue notice on top, the KPI row and the finance widget.
        $unpaid = $this->db->fetchAll("SELECT `id`, `number`, `type`, `total`, `currency`, `due_at` FROM `nx_invoices` WHERE `user_id` = ? AND `status` = 'unpaid' ORDER BY `due_at`", [$user->id]);
        $now = $this->clock->nowString();
        $data['unpaid'] = $unpaid;
        $data['now'] = $now;
        // Totals in the shop currency only (amounts of another currency cannot be added up); the counts cover every invoice.
        $shopCurrency = strtoupper($this->settings->string('general.default_currency') ?: 'EUR');
        $sum = static fn (array $invoices): int => array_sum(array_map(
            static fn (array $i): int => strtoupper((string) $i['currency']) === $shopCurrency ? (int) $i['total'] : 0,
            $invoices,
        ));
        $data['unpaid_total'] = $sum($unpaid);
        $overdue = array_values(array_filter($unpaid, static fn (array $i): bool => (string) $i['due_at'] < $now));
        $data['unpaid_overdue'] = count($overdue);
        $data['unpaid_overdue_total'] = $sum($overdue);

        if (in_array('kpis', $visible, true)) {
            $data['kpis'] = $this->kpis($user, $active(), $shared(), $unpaid, $data['unpaid_overdue'], $this->settings->bool('system.tickets_enabled') ? $ticketCounts() : null);
        }

        if (in_array('actions', $visible, true)) {
            $data['actions'] = $this->actions($canOrder(), $orderable());
        }

        if (in_array('categories', $visible, true)) {
            $data['categories'] = ServiceCategories::tiles(
                [...$active(), ...array_map(static fn (array $entry): Service => $entry['service'], $shared())],
                $orderable(),
                $canOrder(),
            );
        }

        if (in_array('onboarding', $visible, true)) {
            $data['onboarding'] = array_key_exists($user->id, $this->onboardingMemo) ? $this->onboardingMemo[$user->id] : $this->onboarding->forUser($user);
        }
        $this->onboardingMemo = [];

        if (in_array('services', $visible, true)) {
            // Own services first, then the ones shared with the user; one card build for both (one set of queries).
            $map = [];
            foreach ($shared() as $entry) {
                $map[$entry['service']->id] = ['owner' => $entry['owner'], 'permissions' => $entry['permissions']];
            }
            $cards = $this->cards->build([...$active(), ...array_map(static fn (array $entry): Service => $entry['service'], $shared())], $map, $user);
            $data['service_cards'] = array_slice($cards, 0, self::SERVICE_CARDS);
            $data['service_cards_more'] = max(0, count($cards) - self::SERVICE_CARDS);
        }

        if (in_array('finance', $visible, true)) {
            $data['finance'] = $this->finance($user, $active(), $unpaid);
        }

        if (in_array('activity', $visible, true)) {
            $data['activity'] = $this->activity->forUser($user->id);
        }

        if (in_array('tickets', $visible, true)) {
            $data['tickets'] = $this->db->fetchAll(
                "SELECT `id`, `subject`, `status`, `updated_at` FROM `nx_tickets` WHERE `user_id` = ? AND `status` <> 'closed' ORDER BY `updated_at` DESC LIMIT 4",
                [$user->id],
            );
            $data['open_tickets'] = array_sum($ticketCounts());
        }

        if (in_array('status', $visible, true)) {
            $data['system_status'] = $this->systemStatus();
        }

        if (in_array('whatsapp', $visible, true)) {
            $data['whatsapp'] = $this->whatsapp->view();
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
     * The compact system status: overall state, one line per component
     * group (worst state, how many are operational), the next planned
     * maintenance and the latest blog posts.
     *
     * @return array{state: string, groups: list<array{name: string, state: string, ok: int, total: int}>, upcoming: list<array<string, mixed>>, posts: list<array<string, mixed>>}
     */
    private function systemStatus(): array
    {
        $overview = $this->status->overview();
        $groups = [];
        foreach ($overview['groups'] as $name => $components) {
            $state = StatusService::OPERATIONAL;
            $ok = 0;
            foreach ($components as $component) {
                $state = StatusService::worse($state, (string) $component['effective_status']);
                $ok += (string) $component['effective_status'] === StatusService::OPERATIONAL ? 1 : 0;
            }
            $groups[] = ['name' => (string) $name, 'state' => $state, 'ok' => $ok, 'total' => count($components)];
        }

        return [
            'state' => $overview['state'],
            'groups' => $groups,
            'upcoming' => array_slice($overview['upcoming'], 0, 2),
            'posts' => $this->settings->bool('blog.enabled') ? $this->blog->latest(3) : [],
        ];
    }

    /**
     * Quick actions: ordering (only what the customer may order and the
     * shop offers), a new ticket and a credit top-up.
     *
     * @param list<array<string, mixed>> $orderable
     * @return list<array{id: string, label: string, text: string, icon: string, href: string}>
     */
    private function actions(bool $canOrder, array $orderable): array
    {
        $categories = array_fill_keys(array_map(static fn (array $p): string => (string) $p['category'], $orderable), true);
        $actions = [];
        if ($canOrder && array_intersect_key($categories, array_fill_keys(ProductCategory::groups()['server']['categories'], true)) !== []) {
            $actions[] = ['id' => 'server', 'label' => 'Order a server', 'text' => 'VPS, containers and dedicated servers', 'icon' => 'server', 'href' => '/store?group=server'];
        }
        if ($canOrder && isset($categories[ProductCategory::WEBHOSTING])) {
            $actions[] = ['id' => 'webhosting', 'label' => 'Order webhosting', 'text' => 'Space for your websites', 'icon' => 'cloud', 'href' => '/store?category=' . ProductCategory::WEBHOSTING];
        }
        if ($canOrder && isset($categories[ProductCategory::DOMAIN])) {
            $actions[] = ['id' => 'domain', 'label' => 'Register a domain', 'text' => 'Check and register a name', 'icon' => 'globe', 'href' => '/store?category=' . ProductCategory::DOMAIN];
        }
        if ($this->settings->bool('system.tickets_enabled')) {
            $actions[] = ['id' => 'ticket', 'label' => 'Open support ticket', 'text' => 'We are here to help', 'icon' => 'life-buoy', 'href' => '/tickets/create'];
        }
        if ($this->settings->bool('payments.credit.enabled')) {
            $actions[] = ['id' => 'credit', 'label' => 'Add wallet credit', 'text' => 'Pay renewals from your balance', 'icon' => 'coins', 'href' => \Nebrix\Shell\WalletLink::TOP_UP_URL];
        }

        return $actions;
    }

    /**
     * The finance card: wallet balance and automatic payments, monthly
     * costs, the first open invoices, the next payments and the latest
     * transactions – one place for everything money-related.
     *
     * @param list<Service> $active
     * @param list<array<string, mixed>> $unpaid
     * @return array{balance: int, credit_enabled: bool, auto_pay: bool, saved_method: string|null, product_count: int, monthly_costs: int, invoices: list<array<string, mixed>>, invoices_more: int, payments: list<array<string, mixed>>, payment_days: int, transactions: list<array<string, mixed>>, tab: string}
     */
    private function finance(User $user, array $active, array $unpaid): array
    {
        $creditEnabled = $this->settings->bool('payments.credit.enabled');
        $savedMethod = null;
        if ($this->stripe->savedMethodsEnabled() && (int) ($user->attribute('auto_pay_saved') ?? 0) === 1) {
            $method = $this->methods->defaultFor($user->id);
            if ($method !== null) {
                $savedMethod = $method['type'] === 'sepa_debit'
                    ? trim('SEPA ' . ($method['last4'] !== null ? '•••• ' . $method['last4'] : ''))
                    : trim(ucfirst((string) ($method['brand'] ?? 'Card')) . ($method['last4'] !== null ? ' •••• ' . $method['last4'] : ''));
            }
        }
        $payments = $this->upcoming->forUser($user, self::FINANCE_ROWS + 1);

        return [
            'balance' => $user->creditBalance,
            'credit_enabled' => $creditEnabled,
            'auto_pay' => $creditEnabled && $this->settings->bool('billing.auto_pay_credit') && (int) ($user->attribute('auto_pay_credit') ?? 1) === 1,
            'saved_method' => $savedMethod,
            'product_count' => count($active),
            'monthly_costs' => $this->monthlyCosts($user, $active),
            'invoices' => array_slice($unpaid, 0, self::FINANCE_ROWS),
            'invoices_more' => max(0, count($unpaid) - self::FINANCE_ROWS),
            // One row more than shown was fetched to know whether there are further payments.
            'payments' => array_slice($payments, 0, self::FINANCE_ROWS),
            'payments_more' => count($payments) > self::FINANCE_ROWS,
            'payment_days' => max(7, min(120, $this->settings->int('dashboard.upcoming_days') ?: UpcomingPayments::DEFAULT_DAYS)),
            'transactions' => $this->transactions->recentForUser($user->id, self::FINANCE_ROWS),
            // The tab shown first: open invoices when there are any, otherwise the next payments.
            'tab' => $unpaid !== [] || $payments === [] ? 'invoices' : 'upcoming',
        ];
    }

    /**
     * The four KPI cards: active services (own and shared), wallet balance,
     * open invoices and open tickets. Every value is computed from the data
     * already loaded for the page; the only trend is the wallet card's
     * spending of the last 30 days against the 30 days before, shown only when
     * at least two months of paid invoices exist (no fake history).
     *
     * @param list<Service> $own
     * @param list<array{service: Service, owner: string, permissions: list<string>}> $shared
     * @param list<array<string, mixed>> $unpaid
     * @param array<string, int>|null $tickets open tickets by status, null when tickets are switched off
     * @return list<array{id: string, label: string, icon: string, href: string, tone: string, count: int|float, decimals: int, value: int, currency: string|null, hint: array{text: string, params: array<string, int>, money?: int}, trend: array{direction: string, amount: int, currency: string}|null}>
     */
    private function kpis(User $user, array $own, array $shared, array $unpaid, int $overdue, ?array $tickets): array
    {
        $currency = $this->settings->string('general.default_currency') ?: 'EUR';
        $states = ['active' => 0, 'suspended' => 0, 'pending' => 0];
        $seen = [];
        foreach ([...$own, ...array_map(static fn (array $entry): Service => $entry['service'], $shared)] as $service) {
            if (isset($seen[$service->id])) {
                continue;
            }
            $seen[$service->id] = true;
            if ($service->status === Service::STATUS_ACTIVE) {
                $states['active']++;
            } elseif ($service->status === Service::STATUS_SUSPENDED) {
                $states['suspended']++;
            } elseif (in_array($service->status, [Service::STATUS_PENDING, Service::STATUS_PROVISIONING], true)) {
                $states['pending']++;
            }
        }
        $kpis = [[
            'id' => 'services', 'label' => 'Active services', 'icon' => 'server', 'href' => '/services?status=active',
            'tone' => $states['suspended'] > 0 ? 'warning' : ($states['active'] > 0 ? 'success' : 'neutral'),
            'count' => $states['active'], 'decimals' => 0, 'value' => $states['active'], 'currency' => null,
            'hint' => match (true) {
                $states['suspended'] > 0 => ['text' => ':n suspended|:n suspended', 'params' => ['n' => $states['suspended']]],
                $states['pending'] > 0 => ['text' => ':n being set up|:n being set up', 'params' => ['n' => $states['pending']]],
                $states['active'] > 0 => ['text' => 'All services are running.', 'params' => []],
                default => ['text' => 'No active services yet.', 'params' => []],
            },
            'trend' => null,
        ]];

        $creditEnabled = $this->settings->bool('payments.credit.enabled');
        $autoPay = $creditEnabled && $this->settings->bool('billing.auto_pay_credit') && (int) ($user->attribute('auto_pay_credit') ?? 1) === 1;
        $kpis[] = [
            'id' => 'wallet', 'label' => 'Wallet balance', 'icon' => 'wallet', 'href' => \Nebrix\Shell\WalletLink::URL,
            'tone' => $user->creditBalance < 0 ? 'danger' : 'accent',
            'count' => $user->creditBalance / 100, 'decimals' => 2, 'value' => $user->creditBalance, 'currency' => $currency,
            'hint' => match (true) {
                $user->creditBalance < 0 => ['text' => 'Your balance is negative.', 'params' => []],
                !$creditEnabled => ['text' => 'Credit from refunds and gift cards.', 'params' => []],
                $autoPay => ['text' => 'Renewals are paid from your credit.', 'params' => []],
                default => ['text' => 'Automatic payment from credit is off.', 'params' => []],
            },
            'trend' => $this->spendingTrend($user->id),
        ];

        $total = array_sum(array_map(static fn (array $i): int => (int) $i['total'], array_filter($unpaid, static fn (array $i): bool => strtoupper((string) $i['currency']) === $currency)));
        $kpis[] = [
            'id' => 'invoices', 'label' => 'Open invoices', 'icon' => 'receipt', 'href' => '/invoices',
            'tone' => $overdue > 0 ? 'danger' : ($unpaid !== [] ? 'warning' : 'success'),
            'count' => count($unpaid), 'decimals' => 0, 'value' => count($unpaid), 'currency' => null,
            'hint' => match (true) {
                $overdue > 0 => ['text' => ':total open · :n overdue|:total open · :n overdue', 'params' => ['n' => $overdue], 'money' => $total],
                $unpaid !== [] => ['text' => ':total open', 'params' => [], 'money' => $total],
                default => ['text' => 'All invoices are paid.', 'params' => []],
            },
            'trend' => null,
        ];

        if ($tickets !== null) {
            $open = array_sum($tickets);
            $kpis[] = [
                'id' => 'tickets', 'label' => 'Open tickets', 'icon' => 'life-buoy', 'href' => '/tickets',
                'tone' => $tickets['answered'] > 0 ? 'accent' : ($open > 0 ? 'warning' : 'neutral'),
                'count' => $open, 'decimals' => 0, 'value' => $open, 'currency' => null,
                'hint' => match (true) {
                    $tickets['answered'] > 0 => ['text' => ':n answered – your reply is pending|:n answered – your reply is pending', 'params' => ['n' => $tickets['answered']]],
                    $open > 0 => ['text' => 'Waiting for support', 'params' => []],
                    default => ['text' => 'No open tickets.', 'params' => []],
                },
                'trend' => null,
            ];
        }

        return $kpis;
    }

    /**
     * Spending of the last 30 days against the 30 days before, only when the
     * customer has paid invoices in at least two of the last twelve months
     * (paid invoices in the shop currency, credit top-ups excluded – the
     * same rule as the spending chart of the invoice overview).
     *
     * @return array{direction: string, amount: int, currency: string}|null
     */
    private function spendingTrend(int $userId): ?array
    {
        $currency = $this->settings->string('general.default_currency') ?: 'EUR';
        $now = $this->clock->now();
        $rows = $this->db->fetchAll(
            "SELECT `total`, `paid_at` FROM `nx_invoices` WHERE `user_id` = ? AND `status` = 'paid' AND `type` <> 'credit' AND `currency` = ? AND `paid_at` >= ?",
            [$userId, $currency, $now->modify('-12 months')->format('Y-m-d H:i:s')],
        );
        $months = [];
        $history = false;
        $current = 0;
        $previous = 0;
        $since = $now->modify('-30 days')->format('Y-m-d H:i:s');
        $before = $now->modify('-60 days')->format('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $paidAt = (string) $row['paid_at'];
            $months[substr($paidAt, 0, 7)] = true;
            $history = $history || $paidAt < $before;
            if ($paidAt >= $since) {
                $current += (int) $row['total'];
            } elseif ($paidAt >= $before) {
                $previous += (int) $row['total'];
            }
        }
        // A comparison needs real history: paid invoices in two months and one older than both periods,
        // so the "30 days before" lie inside the time the account has been paying.
        if (count($months) < 2 || !$history) {
            return null;
        }

        return ['direction' => $current > $previous ? 'up' : ($current < $previous ? 'down' : 'flat'), 'amount' => $current, 'currency' => $currency];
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
