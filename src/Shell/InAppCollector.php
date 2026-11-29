<?php

declare(strict_types=1);

namespace Nebrix\Shell;

use Nebrix\Authorization\Permission;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Scheduler task: in-app notifications for events that send no e-mail –
 * for staff a new ticket (tickets.view), an order held for fraud review
 * (orders.view) and an add-on waiting for manual setup (services.view);
 * for customers an accepted team invitation.
 *
 * Like the staff Discord notifier it reads new rows since the last run
 * (cursors in nx_notification_cursors) instead of hooking into the code
 * that creates them; the first run only records the starting point (no
 * backlog). Each recipient gets an event once (dedupe key).
 */
final class InAppCollector
{
    private const BATCH = 200;
    /** Overlap of the time-based queries; duplicates are prevented by the dedupe key. */
    private const OVERLAP = '-5 minutes';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly InAppNotifications $notifications,
    ) {
    }

    /** @return int notifications created */
    public function collect(): int
    {
        $now = $this->clock->nowString();
        $since = $this->cursor('since');
        if ($since === null) {
            $this->setCursor('ticket_id', (string) (int) $this->db->fetchValue('SELECT MAX(`id`) FROM `nx_tickets`'));
            $this->setCursor('since', $now);

            return 0;
        }
        $since = (new \DateTimeImmutable($since))->modify(self::OVERLAP)->format('Y-m-d H:i:s');
        $created = 0;

        // New tickets → staff who may see tickets.
        $lastTicket = (int) ($this->cursor('ticket_id') ?? 0);
        $tickets = $this->db->fetchAll('SELECT `id`, `subject` FROM `nx_tickets` WHERE `id` > ? ORDER BY `id` LIMIT ' . self::BATCH, [$lastTicket]);
        if ($tickets !== []) {
            $recipients = $this->staff(Permission::TICKETS_VIEW);
            foreach ($tickets as $ticket) {
                foreach ($recipients as $userId) {
                    $created += (int) $this->notifications->notify($userId, 'staff_ticket', ['id' => (int) $ticket['id'], 'subject' => (string) $ticket['subject']], '/admin/tickets/' . (int) $ticket['id'], 'ticket:' . $ticket['id'], InAppNotifications::STAFF);
                }
                $lastTicket = max($lastTicket, (int) $ticket['id']);
            }
            $this->setCursor('ticket_id', (string) $lastTicket);
        }

        // Orders held for the fraud review → staff who may see orders.
        $orders = $this->db->fetchAll(
            "SELECT `id`, `number` FROM `nx_orders` WHERE `fraud_status` = 'review' AND `fraud_checked_at` >= ? ORDER BY `id` LIMIT " . self::BATCH,
            [$since],
        );
        if ($orders !== []) {
            $recipients = $this->staff(Permission::ORDERS_VIEW);
            foreach ($orders as $order) {
                foreach ($recipients as $userId) {
                    $created += (int) $this->notifications->notify($userId, 'staff_fraud_review', ['number' => (string) $order['number']], '/admin/orders/review', 'fraud_order:' . $order['id'], InAppNotifications::STAFF);
                }
            }
        }

        // Add-ons waiting for manual setup → staff of the add-on queue.
        $addons = $this->db->fetchAll(
            "SELECT `id`, `name` FROM `nx_service_addons` WHERE `status` = 'pending' AND `fulfilment` = 'manual' AND `updated_at` >= ? ORDER BY `id` LIMIT " . self::BATCH,
            [$since],
        );
        if ($addons !== []) {
            $recipients = $this->staff(Permission::SERVICES_VIEW);
            foreach ($addons as $addon) {
                foreach ($recipients as $userId) {
                    $created += (int) $this->notifications->notify($userId, 'staff_addon_setup', ['addon' => (string) $addon['name']], '/admin/addon-queue', 'addon:' . $addon['id'], InAppNotifications::STAFF);
                }
            }
        }

        // Accepted team invitations → the account owner.
        $members = $this->db->fetchAll(
            "SELECT m.`id`, m.`owner_id`, u.`first_name`, u.`last_name`, u.`email` FROM `nx_account_members` m JOIN `nx_users` u ON u.`id` = m.`member_id`
              WHERE m.`status` = 'active' AND m.`accepted_at` >= ? ORDER BY m.`id` LIMIT " . self::BATCH,
            [$since],
        );
        foreach ($members as $member) {
            $name = trim((string) $member['first_name'] . ' ' . (string) $member['last_name']);
            $created += (int) $this->notifications->notify((int) $member['owner_id'], 'team_joined', ['name' => $name !== '' ? $name : (string) $member['email']], '/account/team', 'team_member:' . $member['id']);
        }

        $this->setCursor('since', $now);

        return $created;
    }

    /**
     * Active staff members who may open the administration and hold the
     * permission (super administrators hold every permission).
     *
     * @return list<int>
     */
    private function staff(string $permission): array
    {
        return array_map('intval', array_column($this->db->fetchAll(
            "SELECT u.`id` FROM `nx_users` u JOIN `nx_roles` r ON r.`id` = u.`role_id`
              WHERE u.`status` = 'active' AND r.`is_staff` = 1
                AND (r.`slug` = 'super_admin' OR (
                    EXISTS (SELECT 1 FROM `nx_role_permissions` p WHERE p.`role_id` = r.`id` AND p.`permission` = ?)
                    AND EXISTS (SELECT 1 FROM `nx_role_permissions` a WHERE a.`role_id` = r.`id` AND a.`permission` = ?)))
              ORDER BY u.`id` LIMIT 500",
            [$permission, Permission::ADMIN_ACCESS],
        ), 'id'));
    }

    private function cursor(string $name): ?string
    {
        $value = $this->db->fetchValue('SELECT `value` FROM `nx_notification_cursors` WHERE `name` = ?', [$name]);

        return $value === null || $value === false ? null : (string) $value;
    }

    private function setCursor(string $name, string $value): void
    {
        $now = $this->clock->nowString();
        $this->db->run(
            'INSERT INTO `nx_notification_cursors` (`name`, `value`, `updated_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `value` = ?, `updated_at` = ?',
            [$name, $value, $now, $value, $now],
        );
    }
}
