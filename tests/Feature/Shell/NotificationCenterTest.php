<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use DateTimeImmutable;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Mail\Mailer;
use Nebrix\Shell\InAppCollector;
use Nebrix\Shell\InAppNotifications;
use Nebrix\Support\TicketRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\ShellTestHelpers;
use Nebrix\View\Translator;

/**
 * Notification center (bell): entries are created at the existing event
 * points (queued e-mails, scheduler collector), stored as text keys and
 * translated when shown, scoped to the user and area (no IDOR), changed
 * only by POST with CSRF token, and removed after the retention period.
 */
final class NotificationCenterTest extends FeatureTestCase
{
    use ShellTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-06-25 12:00:00'));
    }

    private function inApp(): InAppNotifications
    {
        return $this->app->container()->get(InAppNotifications::class);
    }

    /** @return list<array<string, mixed>> */
    private function rows(User $user): array
    {
        return $this->db->fetchAll('SELECT * FROM nx_user_notifications WHERE user_id = ? ORDER BY id', [$user->id]);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>, 2: string, 3: string, 4: string|null}>
     */
    public static function mailEvents(): iterable
    {
        $url = 'http://localhost';
        yield 'invoice created' => ['invoice_created', ['invoice_number' => 'RE-1', 'invoice_total' => '11,90 €', 'invoice_url' => $url . '/invoices/7'], 'invoice_created', 'Neue Rechnung RE-1', '/invoices/7'];
        yield 'payment received' => ['payment_confirmation', ['invoice_number' => 'RE-2', 'amount' => '5,00 €'], 'payment_received', 'Zahlung für Rechnung RE-2 eingegangen', '/invoices'];
        yield 'service ready' => ['service_provisioned', ['service_name' => 'web-01', 'service_url' => $url . '/services/3'], 'service_ready', 'Ihr Dienst „web-01“ ist bereit', '/services/3'];
        yield 'service suspended' => ['service_suspended', ['service_name' => 'web-01', 'reason' => 'x', 'service_url' => $url . '/services/3'], 'service_suspended', 'Ihr Dienst „web-01“ wurde gesperrt', '/services/3'];
        yield 'ticket reply' => ['ticket_reply', ['ticket_subject' => 'Mail', 'ticket_url' => $url . '/tickets/4'], 'ticket_reply', 'Neue Antwort auf Ihr Ticket „Mail“', '/tickets/4'];
        yield 'maintenance' => ['status_maintenance', ['title' => 'Router update', 'status_url' => $url . '/status'], 'maintenance', 'Wartung angekündigt: Router update', '/status'];
        yield 'incident' => ['status_incident', ['title' => 'Network', 'status_url' => $url . '/status'], 'incident', 'Störung: Network', '/status'];
        yield 'order review' => ['order_review', ['order_number' => 'ORD-9'], 'order_review', 'Ihre Bestellung ORD-9 wird geprüft', '/orders'];
        yield 'foreign link' => ['invoice_created', ['invoice_number' => 'RE-3', 'invoice_url' => 'https://evil.example/invoices/7'], 'invoice_created', 'Neue Rechnung RE-3', null];
    }

    /**
     * @param array<string, string> $variables
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mailEvents')]
    public function testQueuedEmailsCreateTranslatedNotifications(string $template, array $variables, string $type, string $german, ?string $link): void
    {
        $customer = $this->createUser(attributes: ['language' => 'de']);
        $this->app->container()->get(Mailer::class)->queue($customer->email, null, $template, ['name' => 'Test'] + $variables);

        $rows = $this->rows($customer);
        self::assertCount(1, $rows);
        self::assertSame($type, $rows[0]['type']);
        self::assertSame('customer', $rows[0]['audience']);
        self::assertSame($link, $rows[0]['link']);
        // Stored as key + parameters, translated when shown.
        self::assertSame(InAppNotifications::TYPES[$type]['title'], $rows[0]['title_key']);
        $translator = $this->app->container()->get(Translator::class);
        $translator->setLocale('de');
        self::assertSame($german, $this->inApp()->latest($customer->id, 'customer')[0]['title']);
        $translator->setLocale('en');
    }

    public function testInAppEntriesIgnoreTheEmailSettingAndAreCreatedOnce(): void
    {
        $customer = $this->createUser();
        $this->actingAs($customer);
        $this->post('/account/notifications', []); // every optional e-mail off
        $ticketId = $this->app->container()->get(TicketRepository::class)->create($customer->id, 'Question', 'A question.', null, 'normal');
        $this->actingAs($this->createUser(Role::SUPPORT));
        $this->post('/admin/tickets/' . $ticketId . '/reply', ['message' => 'Here is the answer.']);

        self::assertFalse($this->mailQueued('ticket_reply'), 'The e-mail is switched off.');
        $rows = $this->rows($customer);
        self::assertCount(1, $rows, 'The bell still shows the reply.');
        self::assertSame('/tickets/' . $ticketId, $rows[0]['link']);

        // The same e-mail key or invoice number never creates a second entry.
        $mailer = $this->app->container()->get(Mailer::class);
        $mailer->queue($customer->email, null, 'invoice_created', ['invoice_number' => 'RE-5', 'invoice_url' => 'http://localhost/invoices/5']);
        $mailer->queue($customer->email, null, 'invoice_created', ['invoice_number' => 'RE-5', 'invoice_url' => 'http://localhost/invoices/5']);
        $mailer->queue($customer->email, null, 'service_suspended', ['service_name' => 'a'], null, [], null, [], [], 'suspend:1');
        $mailer->queue($customer->email, null, 'service_suspended', ['service_name' => 'a'], null, [], null, [], [], 'suspend:1');
        self::assertSame(['ticket_reply', 'invoice_created', 'service_suspended'], array_column($this->rows($customer), 'type'));

        // E-mails to addresses without an account and staff-only events for customers create nothing.
        $mailer->queue('nobody@example.test', null, 'invoice_created', ['invoice_number' => 'RE-6']);
        $mailer->queue($customer->email, null, 'ticket_assigned', ['ticket_id' => '1', 'ticket_subject' => 'x']);
        self::assertCount(3, $this->rows($customer));
        self::assertSame(3, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_user_notifications'));
    }

    public function testStaffGetAssignedTicketsInTheAdministration(): void
    {
        $support = $this->createUser(Role::SUPPORT);
        $this->app->container()->get(Mailer::class)->queue($support->email, null, 'ticket_assigned', ['ticket_id' => '12', 'ticket_subject' => 'VPN', 'ticket_url' => 'http://localhost/admin/tickets/12']);
        $rows = $this->rows($support);
        self::assertSame('staff', $rows[0]['audience']);
        self::assertSame('/admin/tickets/12', $rows[0]['link']);

        $this->actingAs($support);
        self::assertSame(1, json_decode($this->get('/admin/notifications/feed')->body(), true)['unread']);
        self::assertSame(0, json_decode($this->get('/notifications/feed')->body(), true)['unread'], 'Not shown in the customer area.');
    }

    public function testCollectorNotifiesStaffAndOwnersOfEventsWithoutEmail(): void
    {
        $collector = $this->app->container()->get(InAppCollector::class);
        $customer = $this->createUser();
        $this->makeTicket($customer, 'Old ticket before the first run');
        self::assertSame(0, $collector->collect(), 'The first run only records the starting point.');

        $tickets = $this->staffWith(['tickets.view']);
        $orders = $this->staffWith(['orders.view']);
        $services = $this->staffWith(['services.view']);
        $nothing = $this->staffWith([]);
        $admin = $this->createUser(Role::SUPER_ADMIN);
        $withoutAdminAccess = $this->createUser(Role::CUSTOMER);

        $ticket = $this->makeTicket($customer, 'Server down');
        $this->clock()->freeze(new DateTimeImmutable('2026-06-25 12:01:00'));
        $order = $this->makeOrder($customer, 'ORD-REVIEW-1');
        $this->db->run("UPDATE nx_orders SET fraud_status = 'review', fraud_checked_at = ? WHERE id = ?", [$this->clock()->nowString(), $order]);
        $service = $this->makeService($customer, 'vps-1');
        $this->db->insert('nx_service_addons', ['service_id' => $service, 'user_id' => $customer->id, 'kind' => 'ipv4', 'name' => 'Extra IPv4', 'quantity' => 1, 'unit_price' => 100, 'recurring_amount' => 100, 'currency' => 'EUR',
            'status' => 'pending', 'fulfilment' => 'manual', 'created_at' => $this->clock()->nowString(), 'updated_at' => $this->clock()->nowString()]);
        $member = $this->createUser(attributes: ['first_name' => 'Mia', 'last_name' => 'Member']);
        $this->shareAccount($customer, $member, ['services.view']);

        $created = $collector->collect();
        self::assertSame(['staff_ticket'], array_column($this->rows($tickets), 'type'));
        self::assertSame('/admin/tickets/' . $ticket, $this->rows($tickets)[0]['link']);
        self::assertSame(['staff_fraud_review'], array_column($this->rows($orders), 'type'));
        self::assertSame(['staff_addon_setup'], array_column($this->rows($services), 'type'));
        self::assertSame([], $this->rows($nothing));
        self::assertSame([], $this->rows($withoutAdminAccess));
        self::assertEqualsCanonicalizing(['staff_ticket', 'staff_fraud_review', 'staff_addon_setup'], array_column($this->rows($admin), 'type'));
        $ownerRows = $this->rows($customer);
        self::assertSame(['team_joined'], array_column($ownerRows, 'type'));
        self::assertSame('customer', $ownerRows[0]['audience']);
        self::assertSame(['name' => 'Mia Member'], json_decode((string) $ownerRows[0]['params'], true));
        self::assertSame(7, $created);

        // A second run (overlapping time window) creates nothing new.
        $this->clock()->freeze(new DateTimeImmutable('2026-06-25 12:02:00'));
        self::assertSame(0, $collector->collect());
    }

    public function testEndpointsAreScopedToTheOwnerAndRequireCsrf(): void
    {
        $alice = $this->createUser();
        $bob = $this->createUser();
        $this->inApp()->notify($alice->id, 'invoice_created', ['number' => 'RE-A'], '/invoices/1');
        $this->inApp()->notify($alice->id, 'ticket_reply', ['subject' => '<script>alert(1)</script>'], '/tickets/2');
        $this->inApp()->notify($bob->id, 'invoice_created', ['number' => 'RE-B'], '/invoices/3');
        [$first, $second] = array_map('intval', array_column($this->rows($alice), 'id'));
        $bobs = (int) $this->rows($bob)[0]['id'];

        $this->actingAs($alice);
        $feed = json_decode($this->get('/notifications/feed')->body(), true);
        self::assertSame(2, $feed['unread']);
        self::assertSame('New reply to your ticket “<script>alert(1)</script>”', $feed['items'][0]['title'], 'Plain text; the dropdown uses textContent.');
        self::assertSame('New invoice RE-A', $feed['items'][1]['title']);
        self::assertStringNotContainsString('RE-B', json_encode($feed, JSON_THROW_ON_ERROR));

        // The list page escapes the stored text.
        $page = $this->get('/notifications')->body();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page);
        self::assertStringNotContainsString('<script>alert(1)</script>', $page);

        // IDOR: Bob's entry cannot be read, opened or marked by Alice.
        self::assertSame(404, $this->post('/notifications/' . $bobs . '/read')->status());
        self::assertSame(404, $this->post('/notifications/' . $bobs . '/open')->status());
        self::assertNull($this->db->fetchValue('SELECT read_at FROM nx_user_notifications WHERE id = ?', [$bobs]));

        // CSRF: POST without token is refused.
        self::assertSame(419, $this->post('/notifications/' . $first . '/read', [], false)->status());
        self::assertSame(419, $this->post('/notifications/read-all', [], false)->status());
        self::assertNull($this->db->fetchValue('SELECT read_at FROM nx_user_notifications WHERE id = ?', [$first]));

        // JSON read, open → redirect to the target, read all.
        $read = $this->send(\Nebrix\Http\Request::create('POST', '/notifications/' . $first . '/read', ['_token' => $this->csrfToken()], $this->cookies, ['REMOTE_ADDR' => $this->clientIp, 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'NebrixTest/1.0', 'HTTP_ACCEPT' => 'application/json']));
        self::assertSame(['unread' => 1], json_decode($read->body(), true));
        $this->assertRedirect($this->post('/notifications/' . $second . '/open'), '/tickets/2');
        self::assertSame(0, $this->inApp()->unreadCount($alice->id, 'customer'));
        $this->inApp()->notify($alice->id, 'order_review', ['number' => 'O-1'], '/orders');
        $this->assertRedirect($this->post('/notifications/read-all'), '/notifications');
        self::assertSame(0, $this->inApp()->unreadCount($alice->id, 'customer'));
        self::assertSame(1, $this->inApp()->unreadCount($bob->id, 'customer'), 'Other users are untouched.');

        // The customer area cannot reach staff entries; customers cannot open the admin endpoints.
        $this->inApp()->notify($alice->id, 'staff_ticket', ['id' => 1, 'subject' => 'x'], '/admin/tickets/1', null, 'staff');
        $staffEntry = (int) $this->db->fetchValue("SELECT id FROM nx_user_notifications WHERE audience = 'staff'");
        self::assertSame(404, $this->post('/notifications/' . $staffEntry . '/read')->status());
        self::assertSame(403, $this->get('/admin/notifications/feed')->status());
        self::assertSame(403, $this->post('/admin/notifications/' . $staffEntry . '/read')->status());

        // Guests are sent to the sign-in.
        $this->cookies = [];
        self::assertTrue($this->get('/notifications/feed')->isRedirect());
    }

    public function testBellShowsTheUnreadCountInBothAreas(): void
    {
        $customer = $this->createUser();
        $this->actingAs($customer);
        $page = $this->get('/dashboard')->body();
        self::assertStringContainsString('data-bell', $page);
        self::assertMatchesRegularExpression('#data-bell-badge aria-hidden="true" hidden>0<#', $page);

        for ($i = 0; $i < 3; $i++) {
            $this->inApp()->notify($customer->id, 'invoice_created', ['number' => 'RE-' . $i], '/invoices/' . $i);
        }
        self::assertMatchesRegularExpression('#data-bell-badge aria-hidden="true">3<#', $this->get('/dashboard')->body());

        $admin = $this->createUser(Role::SUPER_ADMIN);
        for ($i = 0; $i < 120; $i++) {
            $this->inApp()->notify($admin->id, 'staff_ticket', ['id' => $i, 'subject' => 's'], '/admin/tickets/' . $i, null, 'staff');
        }
        $this->actingAs($admin);
        $admin = $this->get('/admin')->body();
        self::assertStringContainsString('data-base="/admin/notifications"', $admin);
        self::assertMatchesRegularExpression('#data-bell-badge aria-hidden="true">99\+<#', $admin);
        self::assertSame(200, $this->get('/admin/notifications')->status());
    }

    public function testOldNotificationsArePruned(): void
    {
        $customer = $this->createUser();
        $this->inApp()->notify($customer->id, 'invoice_created', ['number' => 'OLD'], '/invoices/1');
        $this->clock()->freeze(new DateTimeImmutable('2026-09-24 12:00:01')); // 91 days later
        $this->inApp()->notify($customer->id, 'invoice_created', ['number' => 'NEW'], '/invoices/2');
        self::assertSame(1, $this->inApp()->prune());
        self::assertSame(['{"number":"NEW"}'], array_column($this->rows($customer), 'params'));
    }

    public function testEveryTypeHasAGermanText(): void
    {
        $german = Translator::load(dirname(__DIR__, 3) . '/resources/lang', 'de');
        foreach (InAppNotifications::TYPES as $type => $definition) {
            self::assertArrayHasKey($definition['title'], $german, $type);
        }
    }
}
