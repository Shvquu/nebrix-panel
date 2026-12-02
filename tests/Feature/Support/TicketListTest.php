<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Support;

use Nebrix\Auth\Role;
use Nebrix\Support\TicketRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Customer ticket list of the redesign: status chips with counts, the
 * server-side subject search (q) and the conversation page markup.
 */
final class TicketListTest extends FeatureTestCase
{
    private function ticket(int $userId, string $subject, string $status = 'open'): int
    {
        $tickets = $this->app->container()->get(TicketRepository::class);
        $id = $tickets->create($userId, $subject, 'Details of the request, long enough.', null, 'normal');
        if ($status !== 'open') {
            $tickets->setStatus($id, $status);
        }

        return $id;
    }

    public function testStatusChipsAndSearchFilterOnlyTheOwnTickets(): void
    {
        $alice = $this->createUser();
        $bob = $this->createUser();
        $open = $this->ticket($alice->id, 'Mail server refuses login');
        $closed = $this->ticket($alice->id, 'Domain transfer stuck', 'closed');
        $answered = $this->ticket($alice->id, 'Backup restore for web-01', 'answered');
        $this->ticket($bob->id, 'Mail server of Bob');

        $this->actingAs($alice);
        $page = $this->get('/tickets')->body();
        foreach (['Mail server refuses login', 'Domain transfer stuck', 'Backup restore for web-01'] as $subject) {
            self::assertStringContainsString($subject, $page);
        }
        self::assertStringNotContainsString('Mail server of Bob', $page, 'Only the own tickets.');
        self::assertStringContainsString('href="/tickets?status=closed"', $page);
        self::assertMatchesRegularExpression('#href="/tickets\?status=closed"[^>]*>\s*Closed <span class="ui-tabs__count">1</span>#', $page, 'Chip counts.');
        self::assertMatchesRegularExpression('#href="/tickets"\s+class="is-active" aria-current="page">All <span class="ui-tabs__count">3</span>#', $page);
        self::assertStringContainsString('class="ui-table ui-table--stack table"', $page);

        // Status chip.
        $closedPage = $this->get('/tickets', ['status' => 'closed'])->body();
        self::assertStringContainsString('Domain transfer stuck', $closedPage);
        self::assertStringNotContainsString('Mail server refuses login', $closedPage);
        self::assertStringContainsString('href="/tickets?status=closed" class="is-active" aria-current="page"', $closedPage);
        self::assertSame(200, $this->get('/tickets', ['status' => 'bogus'])->status(), 'Unknown statuses fall back to all tickets.');
        self::assertStringContainsString('Domain transfer stuck', $this->get('/tickets', ['status' => 'bogus'])->body());

        // Subject search, server-side and scoped to the account; wildcards are literal.
        $search = $this->get('/tickets', ['q' => 'mail server'])->body();
        self::assertStringContainsString('Mail server refuses login', $search);
        self::assertStringNotContainsString('Domain transfer stuck', $search);
        self::assertStringNotContainsString('Mail server of Bob', $search);
        self::assertStringContainsString('value="mail server"', $search, 'The search term stays in the field.');
        self::assertStringContainsString('href="/tickets"', $search);
        self::assertStringContainsString('No tickets match your filter.', $this->get('/tickets', ['q' => '%'])->body());
        self::assertStringContainsString('No tickets match your filter.', $this->get('/tickets', ['q' => 'nothing-here'])->body());
        self::assertStringContainsString('href="/tickets"', $this->get('/tickets', ['q' => 'nothing-here'])->body(), 'Reset link.');

        // Search combined with a status keeps both parameters.
        $both = $this->get('/tickets', ['q' => 'web-01', 'status' => 'answered'])->body();
        self::assertStringContainsString('Backup restore for web-01', $both);
        self::assertStringContainsString('name="status" value="answered"', $both);
        self::assertStringContainsString('href="/tickets?q=web-01"', $both, 'Chips keep the search term.');
        self::assertStringContainsString('href="/tickets/' . $answered . '"', $both);
        self::assertStringNotContainsString('href="/tickets/' . $open . '"', $both);
        self::assertStringNotContainsString('href="/tickets/' . $closed . '"', $both);
    }

    public function testConversationPageShowsBubblesCloseConfirmationAndComposer(): void
    {
        $customer = $this->createUser(Role::CUSTOMER, ['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        $id = $this->ticket($customer->id, 'Question about IPv6');
        $tickets = $this->app->container()->get(TicketRepository::class);
        $staff = $this->createUser(Role::SUPPORT);
        $tickets->addMessage($id, $staff->id, true, 'We have <enabled> it.', 'email');

        $this->actingAs($customer);
        $page = $this->get('/tickets/' . $id)->body();
        self::assertStringContainsString('<li class="ticket-msg">', $page);
        self::assertStringContainsString('<li class="ticket-msg is-staff">', $page);
        self::assertStringContainsString('We have &lt;enabled&gt; it.', $page);
        self::assertStringContainsString('via e-mail', $page);
        self::assertStringContainsString('action="/tickets/' . $id . '/close" data-confirm="Close this ticket?"', $page);
        self::assertStringContainsString('data-confirm-ok="Close ticket"', $page);
        self::assertStringContainsString('<dialog class="ui-dialog ui-dialog--sm ui-dialog--confirm" data-confirm-dialog', $page, 'Shared confirmation dialog of the layout.');
        self::assertStringContainsString('action="/tickets/' . $id . '/reply"', $page);
        self::assertStringContainsString('name="message"', $page);
        self::assertStringContainsString('Answered', $page, 'Status badge wording for customers.');
        self::assertDoesNotMatchRegularExpression('#\sstyle="#', $page);

        // Closed tickets lose the close button and offer the reopening reply.
        $this->post('/tickets/' . $id . '/close');
        $closed = $this->get('/tickets/' . $id)->body();
        self::assertStringNotContainsString('/tickets/' . $id . '/close"', $closed);
        self::assertStringContainsString('Reply (reopens the ticket)', $closed);

        // Other customers still get 404 (unchanged authorization).
        $this->actingAs($this->createUser());
        self::assertSame(404, $this->get('/tickets/' . $id)->status());
        self::assertStringNotContainsString('Question about IPv6', $this->get('/tickets', ['q' => 'IPv6'])->body());
    }
}
