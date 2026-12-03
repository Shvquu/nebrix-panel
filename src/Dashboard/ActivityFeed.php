<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Database\Connection;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Shell\InAppNotifications;

/**
 * The activity feed of the dashboard: the latest events of the account,
 * read from the tables that already record them (orders, invoices,
 * transactions, services, package changes, tickets, credit ledger, team)
 * with one UNION ALL statement whose every branch is scoped to the user.
 * Nothing is stored twice; the feed is a view of what happened.
 *
 * Each event is rendered with an icon, a translated title (English source
 * text with placeholders, as the in-app notifications do), the relative
 * time and a link into the panel.
 */
class ActivityFeed
{
    public const LIMIT = 10;

    /**
     * kind => title (placeholders: name, number, subject, amount, gateway, reason), icon, tone
     *
     * @var array<string, array{title: string, icon: string, tone: string}>
     */
    public const KINDS = [
        'order' => ['title' => 'Order :number placed', 'icon' => 'cart', 'tone' => 'accent'],
        'invoice_created' => ['title' => 'Invoice :number created', 'icon' => 'receipt', 'tone' => 'neutral'],
        'renewal_created' => ['title' => 'Renewal invoice :number created', 'icon' => 'refresh', 'tone' => 'neutral'],
        'invoice_paid' => ['title' => 'Invoice :number paid (:amount)', 'icon' => 'check', 'tone' => 'success'],
        'payment' => ['title' => 'Payment of :amount via :gateway', 'icon' => 'wallet', 'tone' => 'success'],
        'refund' => ['title' => 'Refund of :amount via :gateway', 'icon' => 'arrow-left-right', 'tone' => 'info'],
        'service_activated' => ['title' => 'Service “:name” is ready', 'icon' => 'rocket', 'tone' => 'success'],
        'service_suspended' => ['title' => 'Service “:name” has been suspended', 'icon' => 'pause', 'tone' => 'warning'],
        'service_terminated' => ['title' => 'Service “:name” has been terminated', 'icon' => 'x-circle', 'tone' => 'danger'],
        'service_cancelled' => ['title' => 'Order of “:name” has been cancelled', 'icon' => 'ban', 'tone' => 'neutral'],
        'cancellation' => ['title' => 'Cancellation of “:name” received', 'icon' => 'ban', 'tone' => 'neutral'],
        'upgrade' => ['title' => 'Upgrade of “:name” requested', 'icon' => 'trending-up', 'tone' => 'accent'],
        'downgrade' => ['title' => 'Downgrade of “:name” requested', 'icon' => 'arrow-left-right', 'tone' => 'neutral'],
        'ticket_reply' => ['title' => 'Support replied to “:subject”', 'icon' => 'message-circle', 'tone' => 'accent'],
        'ticket_closed' => ['title' => 'Ticket “:subject” has been closed', 'icon' => 'circle-check', 'tone' => 'neutral'],
        'credit_added' => ['title' => ':amount added to your credit', 'icon' => 'coins', 'tone' => 'success'],
        'credit_used' => ['title' => ':amount taken from your credit', 'icon' => 'coins', 'tone' => 'neutral'],
        'team_joined' => ['title' => ':name joined your team', 'icon' => 'users', 'tone' => 'accent'],
    ];

    /** The only suspension reason shown to customers (the scheduler's token "overdue"). */
    public const NOTE_OVERDUE = 'The renewal invoice has not been paid.';

    public function __construct(
        private readonly Connection $db,
        private readonly SettingsRepository $settings,
        private readonly InAppNotifications $notifications,
    ) {
    }

    /**
     * The latest events of the account, newest first.
     *
     * @return list<array{kind: string, title: string, icon: string, tone: string, params: array<string, string>, amount: int|null, currency: string|null, note: string|null, note_translate: bool, href: string, at: string, ago: string}>
     */
    public function forUser(int $userId, int $limit = self::LIMIT): array
    {
        $limit = max(1, min(50, $limit));
        $branch = 'LIMIT ' . $limit;
        // Every branch: kind, happened_at, reference id, title text, amount, currency, detail. Each one scoped by the user
        // and limited on its own so the union never scans more than it shows.
        $sql = "(SELECT 'order' AS kind, `created_at` AS happened_at, `id` AS ref, `number` AS title, `total` AS amount, `currency`, `status` AS detail
                   FROM `nx_orders` WHERE `user_id` = ? ORDER BY `created_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT IF(`type` = 'renewal', 'renewal_created', 'invoice_created'), `created_at`, `id`, `number`, `total`, `currency`, `type`
                   FROM `nx_invoices` WHERE `user_id` = ? ORDER BY `created_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT 'invoice_paid', `paid_at`, `id`, `number`, `total`, `currency`, `type`
                   FROM `nx_invoices` WHERE `user_id` = ? AND `paid_at` IS NOT NULL ORDER BY `paid_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT IF(`type` = 'refund', 'refund', 'payment'), `created_at`, `id`, `gateway`, `amount`, `currency`, `type`
                   FROM `nx_transactions` WHERE `user_id` = ? AND `status` = 'completed' AND (`type` = 'refund' OR `invoice_id` IS NULL)
                  ORDER BY `created_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT 'service_activated', `provisioned_at`, `id`, `name`, NULL, NULL, `status`
                   FROM `nx_services` WHERE `user_id` = ? AND `provisioned_at` IS NOT NULL ORDER BY `provisioned_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT 'service_suspended', `suspended_at`, `id`, `name`, NULL, NULL, IF(`suspension_reason` = 'overdue', 'overdue', NULL)
                   FROM `nx_services` WHERE `user_id` = ? AND `suspended_at` IS NOT NULL ORDER BY `suspended_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT 'service_terminated', `terminated_at`, `id`, `name`, NULL, NULL, `status`
                   FROM `nx_services` WHERE `user_id` = ? AND `terminated_at` IS NOT NULL ORDER BY `terminated_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT 'service_cancelled', `cancelled_at`, `id`, `name`, NULL, NULL, `status`
                   FROM `nx_services` WHERE `user_id` = ? AND `cancelled_at` IS NOT NULL ORDER BY `cancelled_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT 'cancellation', c.`received_at`, c.`service_id`, s.`name`, NULL, NULL, c.`status`
                   FROM `nx_cancellations` c JOIN `nx_services` s ON s.`id` = c.`service_id` AND s.`user_id` = c.`user_id`
                  WHERE c.`user_id` = ? AND c.`kind` <> 'withdrawal' ORDER BY c.`received_at` DESC, c.`id` DESC {$branch})
          UNION ALL (SELECT IF(c.`direction` = 'downgrade', 'downgrade', 'upgrade'), c.`created_at`, c.`service_id`, s.`name`, NULL, NULL, c.`status`
                   FROM `nx_service_changes` c JOIN `nx_services` s ON s.`id` = c.`service_id` AND s.`user_id` = c.`user_id`
                  WHERE c.`user_id` = ? ORDER BY c.`created_at` DESC, c.`id` DESC {$branch})
          UNION ALL (SELECT 'ticket_reply', m.`created_at`, t.`id`, t.`subject`, NULL, NULL, NULL
                   FROM `nx_ticket_messages` m JOIN `nx_tickets` t ON t.`id` = m.`ticket_id`
                  WHERE t.`user_id` = ? AND m.`is_staff` = 1 ORDER BY m.`created_at` DESC, m.`id` DESC {$branch})
          UNION ALL (SELECT 'ticket_closed', `closed_at`, `id`, `subject`, NULL, NULL, NULL
                   FROM `nx_tickets` WHERE `user_id` = ? AND `closed_at` IS NOT NULL ORDER BY `closed_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT IF(`amount` < 0, 'credit_used', 'credit_added'), `created_at`, `id`, `reason`, ABS(`amount`), NULL, `reference_type`
                   FROM `nx_credit_ledger` WHERE `user_id` = ? ORDER BY `created_at` DESC, `id` DESC {$branch})
          UNION ALL (SELECT 'team_joined', m.`accepted_at`, m.`id`, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.`first_name`, ''), ' ', COALESCE(u.`last_name`, ''))), ''), m.`email`), NULL, NULL, NULL
                   FROM `nx_account_members` m LEFT JOIN `nx_users` u ON u.`id` = m.`member_id`
                  WHERE m.`owner_id` = ? AND m.`accepted_at` IS NOT NULL ORDER BY m.`accepted_at` DESC, m.`id` DESC {$branch})
          ORDER BY happened_at DESC, ref DESC LIMIT {$limit}";
        $rows = $this->db->fetchAll($sql, array_fill(0, 14, $userId));
        $currency = $this->settings->string('general.default_currency') ?: 'EUR';
        $events = [];
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            if (!isset(self::KINDS[$kind])) {
                continue;
            }
            $ref = (int) $row['ref'];
            $title = mb_substr(trim((string) $row['title']), 0, 150);
            $events[] = [
                'kind' => $kind,
                'title' => self::KINDS[$kind]['title'],
                'icon' => self::KINDS[$kind]['icon'],
                'tone' => self::KINDS[$kind]['tone'],
                'params' => match (true) {
                    str_starts_with($kind, 'service_') || in_array($kind, ['cancellation', 'upgrade', 'downgrade', 'team_joined'], true) => ['name' => $title],
                    str_starts_with($kind, 'ticket_') => ['subject' => $title],
                    in_array($kind, ['payment', 'refund'], true) => ['gateway' => ucfirst($title)],
                    str_starts_with($kind, 'credit_') => [],
                    default => ['number' => $title],
                },
                'amount' => $row['amount'] !== null ? (int) $row['amount'] : null,
                'currency' => $row['amount'] !== null ? strtoupper((string) ($row['currency'] ?? $currency)) : null,
                // Text below the title: the reason of a credit entry (as on the wallet page). A suspension only
                // explains the one reason customers are told elsewhere (unpaid renewal); other reasons are internal.
                'note' => match ($kind) {
                    'credit_added', 'credit_used' => $title !== '' ? $title : null,
                    'service_suspended' => $row['detail'] === 'overdue' ? self::NOTE_OVERDUE : null,
                    default => null,
                },
                'note_translate' => $kind === 'service_suspended',
                'href' => match ($kind) {
                    'order' => '/orders',
                    'invoice_created', 'renewal_created', 'invoice_paid' => '/invoices/' . $ref,
                    'payment', 'refund' => '/transactions',
                    'service_activated', 'service_suspended', 'service_cancelled', 'cancellation', 'upgrade', 'downgrade' => '/services/' . $ref,
                    'service_terminated' => '/services',
                    'ticket_reply', 'ticket_closed' => '/tickets/' . $ref,
                    'credit_added', 'credit_used' => \Nebrix\Shell\WalletLink::URL,
                    default => '/account/team',
                },
                'at' => (string) $row['happened_at'],
                'ago' => $this->notifications->ago((string) $row['happened_at']),
            ];
        }

        return $events;
    }
}
