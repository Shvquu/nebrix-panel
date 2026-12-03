<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use DateTimeImmutable;
use Nebrix\Dashboard\ActivityFeed;
use Nebrix\Tests\FeatureTestCase;

/**
 * Activity feed of the dashboard: the latest events of the account from
 * the tables that record them, newest first, scoped to the user, with one
 * statement.
 */
final class ActivityFeedTest extends FeatureTestCase
{
    use DashboardHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:00:00'));
    }

    public function testTheLatestEventsOfTheAccountNewestFirst(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $mate = $this->createUser('customer', ['first_name' => 'Mia', 'last_name' => 'Muster']);
        $t = static fn (string $time): array => ['created_at' => $time, 'updated_at' => $time];

        $this->db->insert('nx_orders', ['number' => 'ORD-1', 'user_id' => $user->id, 'status' => 'paid', 'currency' => 'EUR', 'total' => 1999] + $t('2026-11-20 09:00:00'));
        $this->db->insert('nx_orders', ['number' => 'ORD-X', 'user_id' => $other->id, 'status' => 'paid', 'currency' => 'EUR', 'total' => 5] + $t('2026-12-01 11:00:00'));
        $invoice = $this->db->insert('nx_invoices', ['number' => 'NX-1', 'user_id' => $user->id, 'type' => 'order', 'status' => 'paid', 'currency' => 'EUR', 'total' => 1999, 'due_at' => '2026-11-27 00:00:00', 'paid_at' => '2026-11-20 09:05:00'] + $t('2026-11-20 09:01:00'));
        $renewal = $this->db->insert('nx_invoices', ['number' => 'NX-2', 'user_id' => $user->id, 'type' => 'renewal', 'status' => 'unpaid', 'currency' => 'EUR', 'total' => 899, 'due_at' => '2026-12-10 00:00:00'] + $t('2026-11-30 03:00:00'));
        $this->db->insert('nx_transactions', ['invoice_id' => $invoice, 'user_id' => $user->id, 'gateway' => 'paypal', 'type' => 'payment', 'status' => 'completed', 'reference' => 'p1', 'amount' => 1999, 'currency' => 'EUR'] + $t('2026-11-20 09:05:00'));
        $this->db->insert('nx_transactions', ['invoice_id' => $invoice, 'user_id' => $user->id, 'gateway' => 'paypal', 'type' => 'refund', 'status' => 'completed', 'reference' => 'r1', 'amount' => 500, 'currency' => 'EUR'] + $t('2026-11-22 10:00:00'));
        $this->db->insert('nx_transactions', ['invoice_id' => null, 'user_id' => $user->id, 'gateway' => 'stripe', 'type' => 'payment', 'status' => 'pending', 'reference' => 'p2', 'amount' => 100, 'currency' => 'EUR'] + $t('2026-11-23 10:00:00'));
        $service = $this->service($user, ['name' => 'Web Server', 'provisioned_at' => '2026-11-20 09:30:00', 'suspended_at' => '2026-11-28 08:00:00', 'suspension_reason' => 'overdue', 'status' => 'suspended']);
        $this->service($user, ['name' => 'Old Box', 'status' => 'terminated', 'terminated_at' => '2026-11-10 00:00:00', 'cancelled_at' => '2026-11-01 00:00:00']);
        $this->service($other, ['name' => 'Foreign', 'provisioned_at' => '2026-12-01 11:30:00']);
        $this->db->insert('nx_service_changes', ['service_id' => $service, 'user_id' => $user->id, 'to_product_id' => 1, 'direction' => 'upgrade', 'status' => 'completed', 'old_recurring' => 899, 'new_recurring' => 1299, 'currency' => 'EUR'] + $t('2026-11-25 12:00:00'));
        $ticket = $this->db->insert('nx_tickets', ['user_id' => $user->id, 'subject' => 'Disk full', 'status' => 'closed', 'closed_at' => '2026-11-27 16:00:00'] + $t('2026-11-26 10:00:00'));
        $this->db->insert('nx_ticket_messages', ['ticket_id' => $ticket, 'user_id' => $user->id, 'is_staff' => 0, 'message' => 'Help', 'created_at' => '2026-11-26 10:00:00']);
        $this->db->insert('nx_ticket_messages', ['ticket_id' => $ticket, 'user_id' => $other->id, 'is_staff' => 1, 'message' => 'Fixed', 'created_at' => '2026-11-27 15:00:00']);
        $this->db->insert('nx_credit_ledger', ['user_id' => $user->id, 'amount' => 2000, 'balance_after' => 2000, 'reason' => 'Top-up', 'created_at' => '2026-11-29 10:00:00']);
        $this->db->insert('nx_credit_ledger', ['user_id' => $user->id, 'amount' => -899, 'balance_after' => 1101, 'reason' => 'Renewal NX-2', 'created_at' => '2026-12-01 10:00:00']);
        $this->db->insert('nx_credit_ledger', ['user_id' => $other->id, 'amount' => 777, 'balance_after' => 777, 'reason' => 'Foreign top-up', 'created_at' => '2026-12-01 11:40:00']);
        $this->member($user, $mate, ['services.view']);
        $this->db->update('nx_account_members', ['accepted_at' => '2026-11-24 09:00:00'], ['member_id' => $mate->id]);

        $events = $this->app->container()->get(ActivityFeed::class)->forUser($user->id);
        $summary = array_map(static fn (array $e): string => $e['kind'] . ' ' . $e['at'] . ' ' . $e['href'], $events);
        self::assertSame([
            'credit_used 2026-12-01 10:00:00 /wallet',
            'renewal_created 2026-11-30 03:00:00 /invoices/' . $renewal,
            'credit_added 2026-11-29 10:00:00 /wallet',
            'service_suspended 2026-11-28 08:00:00 /services/' . $service,
            'ticket_closed 2026-11-27 16:00:00 /tickets/' . $ticket,
            'ticket_reply 2026-11-27 15:00:00 /tickets/' . $ticket,
            'upgrade 2026-11-25 12:00:00 /services/' . $service,
            'team_joined 2026-11-24 09:00:00 /account/team',
            'refund 2026-11-22 10:00:00 /transactions',
            'service_activated 2026-11-20 09:30:00 /services/' . $service,
        ], $summary, 'Ten newest events; pending transactions and payments of invoices (shown as "invoice paid") left out; other accounts never.');
        self::assertSame(['name' => 'Mia Muster'], $events[7]['params']);
        self::assertSame(ActivityFeed::NOTE_OVERDUE, $events[3]['note'], 'The scheduler token is mapped to the sentence customers know.');
        self::assertSame([899, 'EUR', 'Renewal NX-2'], [$events[0]['amount'], $events[0]['currency'], $events[0]['note']]);
        self::assertSame('2 h ago', $events[0]['ago']);

        $all = $this->app->container()->get(ActivityFeed::class)->forUser($user->id, 50);
        self::assertSame(['invoice_paid', 'invoice_created', 'order', 'service_terminated', 'service_cancelled'], array_column(array_slice($all, 10), 'kind'), 'Older events on request; payments of invoices appear as "invoice paid" only.');

        $this->actingAs($user);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('data-widget="activity"', $body);
        self::assertStringContainsString('€8.99 taken from your credit', $body);
        self::assertStringContainsString('Renewal invoice NX-2 created', $body);
        self::assertStringContainsString('Service “Web Server” has been suspended', $body);
        self::assertStringContainsString('Support replied to “Disk full”', $body);
        self::assertStringContainsString('Refund of €5.00 via Paypal', $body);
        self::assertStringContainsString('Mia Muster joined your team', $body);
        self::assertStringContainsString('<time class="dash-feed__time small muted" datetime="2026-12-01T10:00:00Z"', $body);
        self::assertStringNotContainsString('Foreign', $body);
        self::assertStringNotContainsString('ORD-1', $body, 'Older than the ten shown.');
        self::assertNoInlineCode($body);
    }

    public function testInternalSuspensionReasonsStayInternalAndCancellationsComeFromTheCancellationRecords(): void
    {
        $user = $this->createUser('customer', ['language' => 'de']);
        $other = $this->createUser();
        $suspended = $this->service($user, ['name' => 'Game Box', 'provisioned_at' => '2026-11-01 09:00:00', 'suspended_at' => '2026-11-30 08:00:00',
            'suspension_reason' => 'Payment disputed (invoice NX-OTHER-77) – negative credit balance', 'status' => 'suspended']);
        $overdue = $this->service($user, ['name' => 'Late Box', 'provisioned_at' => '2026-11-01 09:00:00', 'suspended_at' => '2026-11-29 08:00:00', 'suspension_reason' => 'overdue', 'status' => 'suspended']);
        $refunded = $this->service($user, ['name' => 'Refunded Box', 'status' => 'cancelled', 'cancelled_at' => '2026-11-28 08:00:00']);
        $foreign = $this->service($other, ['name' => 'Foreign Box', 'provisioned_at' => '2026-11-01 09:00:00']);
        $cancellation = static fn (int $userId, int $serviceId, string $kind, string $at): array => [
            'reference' => 'K-' . $serviceId . '-' . $kind, 'kind' => $kind, 'user_id' => $userId, 'service_id' => $serviceId, 'name' => 'A B', 'email' => 'a@example.com',
            'contract' => 'x', 'status' => 'received', 'received_at' => $at,
        ];
        $this->db->insert('nx_cancellations', $cancellation($user->id, $overdue, 'ordinary', '2026-12-01 09:00:00'));
        $this->db->insert('nx_cancellations', $cancellation($user->id, $suspended, 'withdrawal', '2026-12-01 09:30:00'));
        $this->db->insert('nx_cancellations', $cancellation($other->id, $foreign, 'ordinary', '2026-12-01 10:00:00'));
        // A record that names another account's service is never shown.
        $this->db->insert('nx_cancellations', ['reference' => 'K-MIX'] + $cancellation($user->id, $foreign, 'ordinary', '2026-12-01 10:30:00'));

        $events = $this->app->container()->get(ActivityFeed::class)->forUser($user->id, 50);
        $byKind = [];
        foreach ($events as $event) {
            $byKind[$event['kind']][] = $event;
        }
        self::assertSame([null, ActivityFeed::NOTE_OVERDUE], array_column($byKind['service_suspended'], 'note'), 'Only the unpaid renewal is explained.');
        self::assertSame([['name' => 'Late Box']], array_column($byKind['cancellation'], 'params'), 'The customer\'s own cancellation; withdrawals and foreign services left out.');
        self::assertSame('/services/' . $overdue, $byKind['cancellation'][0]['href']);
        self::assertSame([['name' => 'Refunded Box']], array_column($byKind['service_cancelled'], 'params'));
        self::assertSame('/services/' . $refunded, $byKind['service_cancelled'][0]['href']);

        $this->actingAs($user);
        $body = $this->get('/dashboard')->body();
        self::assertStringNotContainsString('NX-OTHER-77', $body);
        self::assertStringNotContainsString('disputed', $body);
        self::assertStringContainsString('Die Verlängerungsrechnung wurde nicht bezahlt.', $body);
        self::assertStringContainsString('Kündigung von „Late Box“ eingegangen', $body);
        self::assertStringContainsString('Bestellung von „Refunded Box“ wurde storniert', $body);
        self::assertStringNotContainsString('Foreign Box', $body);
    }

    public function testEmptyStateAndTheGermanTexts(): void
    {
        $user = $this->createUser('customer', ['language' => 'de']);
        $this->actingAs($user);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('Letzte Aktivitäten', $body);
        self::assertStringContainsString('Bisher ist noch nichts passiert.', $body);

        $this->service($user, ['name' => 'Box', 'provisioned_at' => '2026-12-01 11:59:30']);
        $body = $this->get('/dashboard')->body();
        self::assertStringContainsString('Dienst „Box“ ist bereit', $body);
        self::assertStringContainsString('Gerade eben', $body);
    }
}
