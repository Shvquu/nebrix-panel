<?php

declare(strict_types=1);

namespace Nebrix\Admin;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Queue\JobQueue;
use Nebrix\Repository\ProductRepository;
use Nebrix\Repository\UserRepository;
use Nebrix\Settings\SettingsRepository;

/**
 * Aggregated figures for the admin dashboard.
 */
class DashboardStats
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly UserRepository $users,
        private readonly ProductRepository $products,
        private readonly JobQueue $jobs,
        private readonly SettingsRepository $settings,
        private readonly \Nebrix\Performance\ProductionChecks $checks,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $currency = $this->settings->string('general.default_currency') ?: 'EUR';
        $monthStart = $this->clock->now()->modify('first day of this month')->setTime(0, 0)->format('Y-m-d H:i:s');

        // Total and month revenue in one pass over the covering index idx_nx_transactions_revenue.
        $revenue = $this->db->fetchOne(
            "SELECT COALESCE(SUM(CASE WHEN `type` = 'payment' THEN `amount` ELSE -`amount` END), 0) AS `total`,
                    COALESCE(SUM(CASE WHEN `created_at` < ? THEN 0 WHEN `type` = 'payment' THEN `amount` ELSE -`amount` END), 0) AS `month`
             FROM `nx_transactions` WHERE `status` = 'completed' AND `currency` = ? AND `gateway` <> 'credit'",
            [$monthStart, $currency],
        ) ?? [];
        // Customers per status in one query.
        $customers = [];
        foreach ($this->db->fetchAll('SELECT u.`status`, COUNT(*) AS `c` FROM `nx_users` u INNER JOIN `nx_roles` r ON r.`id` = u.`role_id` WHERE r.`is_staff` = 0 GROUP BY u.`status`') as $row) {
            $customers[(string) $row['status']] = (int) $row['c'];
        }
        $jobs = $this->jobs->counts();
        $failedServices = (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_services` WHERE `status` = 'failed'");

        return [
            'currency' => $currency,
            'customers_total' => array_sum($customers),
            'customers_active' => $customers['active'] ?? 0,
            'customers_suspended' => $customers['suspended'] ?? 0,
            'customers_pending' => $customers['pending'] ?? 0,
            'orders_total' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_orders`'),
            'orders_pending' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_orders` WHERE `status` = 'pending'"),
            'products_active' => $this->products->countActive(),
            'services_active' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_services` WHERE `status` = 'active'"),
            'services_failed' => $failedServices,
            'invoices_unpaid' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_invoices` WHERE `status` = 'unpaid'"),
            'revenue_month' => (int) ($revenue['month'] ?? 0),
            'revenue_total' => (int) ($revenue['total'] ?? 0),
            'tickets_open' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_tickets` WHERE `status` IN ('open', 'customer_reply')"),
            'recent_transactions' => $this->db->fetchAll(
                'SELECT t.*, u.`email` FROM `nx_transactions` t JOIN `nx_users` u ON u.`id` = t.`user_id` ORDER BY t.`id` DESC LIMIT 6',
            ),
            'recent_customers' => $this->users->recentCustomers(6),
            'integrations' => $this->db->fetchAll(
                'SELECT `id`, `type`, `name`, `is_enabled`, `health_status`, `health_message`, `last_checked_at` FROM `nx_integrations` ORDER BY `type`, `name`',
            ),
            'jobs' => $jobs,
            'scheduler' => $this->db->fetchAll('SELECT * FROM `nx_scheduler_runs` ORDER BY `task`'),
            'notifications' => $this->notifications($jobs, $failedServices),
        ];
    }

    /**
     * Derived system notifications that need staff attention.
     *
     * @param array<string, int>|null $jobs job counts when already known (JobQueue::counts())
     * @param int|null $failedServices number of failed services when already known
     * @return list<array{level: string, message: string, link: string|null}>
     */
    public function notifications(?array $jobs = null, ?int $failedServices = null): array
    {
        $notes = [];
        $jobs ??= $this->jobs->counts();

        if ($this->settings->bool('system.maintenance_mode')) {
            $notes[] = ['level' => 'warning', 'message' => 'Maintenance mode is enabled. Customers cannot use the panel.', 'link' => '/admin/settings/system'];
        }
        if ($jobs['failed'] > 0) {
            $notes[] = ['level' => 'error', 'message' => sprintf('%d background job(s) failed and need attention.', $jobs['failed']), 'link' => '/admin/jobs?status=failed'];
        }
        $failedServices ??= (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_services` WHERE `status` = 'failed'");
        if ($failedServices > 0) {
            $notes[] = ['level' => 'error', 'message' => sprintf('%d service(s) could not be provisioned.', $failedServices), 'link' => '/admin/services?status=failed'];
        }
        $down = (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_integrations` WHERE `is_enabled` = 1 AND `health_status` = 'down'");
        if ($down > 0) {
            $notes[] = ['level' => 'error', 'message' => sprintf('%d integration(s) are unreachable.', $down), 'link' => '/admin/integrations'];
        }
        if (!$this->settings->bool('mail.enabled')) {
            $notes[] = ['level' => 'warning', 'message' => 'SMTP is not enabled. E-mails (verification, password reset, invoices) are only written to the log.', 'link' => '/admin/settings/email'];
        }
        if (\Nebrix\Billing\Documents\Seller::fromSettings($this->settings)->missingForEInvoice() !== []) {
            $notes[] = ['level' => 'warning', 'message' => 'Invoice details are incomplete (company address, VAT ID or tax number, contact person, phone, e-mail). Invoice documents are archived unchanged when they are first created – complete the details before issuing invoices.', 'link' => '/admin/settings/general'];
        }
        if (!$this->settings->bool('payments.paypal.enabled') && !$this->settings->bool('payments.stripe.enabled')) {
            $notes[] = ['level' => 'info', 'message' => 'No online payment provider is enabled.', 'link' => '/admin/settings/payments'];
        }

        if ($this->checks->warnings() > 0) {
            $notes[] = ['level' => 'warning', 'message' => 'The production checks found settings that slow the panel down (OPcache, template cache, class map).', 'link' => '/admin/performance'];
        }

        $lastRun = $this->db->fetchValue('SELECT MAX(`last_finished_at`) FROM `nx_scheduler_runs`');
        if (!is_string($lastRun) || $lastRun < $this->clock->now()->modify('-10 minutes')->format('Y-m-d H:i:s')) {
            $notes[] = ['level' => 'warning', 'message' => 'The scheduler has not run in the last 10 minutes. Renewals, suspensions and health checks are not processed. Configure the cron job (see INSTALLATION.md).', 'link' => '/admin/settings/system'];
        }

        return $notes;
    }
}
