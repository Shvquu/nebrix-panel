<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use Nebrix\Auth\Role;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\ShellTestHelpers;

/**
 * Empty states (macros/empty.twig) on the list pages and the customer's
 * transaction list behind the menu entry "Transactions".
 */
final class EmptyStateTest extends FeatureTestCase
{
    use ShellTestHelpers;

    public function testCustomerListsShowEmptyStatesWithAnAction(): void
    {
        $this->actingAs($this->createUser());
        $expectations = [
            '/orders' => ['No orders yet.', 'href="/store"'],
            '/tickets' => ['You have not opened any tickets yet.', 'href="/tickets/create"'],
            '/transactions' => ['No transactions yet.', 'href="/invoices"'],
            '/account/ssh-keys' => ['You have not added any SSH keys yet.', null],
            '/account/team' => ['You have not invited anyone yet.', null],
            '/notifications' => ['No notifications yet.', null],
        ];
        foreach ($expectations as $path => [$title, $action]) {
            $response = $this->get($path);
            self::assertSame(200, $response->status(), $path);
            $page = $response->body();
            self::assertStringContainsString('<div class="nx-empty', $page, $path);
            self::assertStringContainsString('<p class="nx-empty-title">' . htmlspecialchars($title, ENT_QUOTES) . '</p>', $page, $path);
            self::assertStringContainsString('<svg class="nx-empty-bg"', $page, $path . ': inline illustration');
            if ($action !== null) {
                self::assertMatchesRegularExpression('#<div class="nx-empty-actions">\s*<a class="btn btn-primary[^"]*" ' . preg_quote($action, '#') . '#', $page, $path);
            }
            self::assertDoesNotMatchRegularExpression('#\sstyle="#', $page, $path . ': no inline styles');
        }
    }

    public function testAdminListsShowCompactEmptyRows(): void
    {
        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        foreach (['/admin/orders' => 'No orders.', '/admin/tickets' => 'No tickets.', '/admin/coupons' => 'No coupons yet.', '/admin/jobs' => 'No jobs.', '/admin/notifications' => 'No notifications yet.'] as $path => $title) {
            $page = $this->get($path)->body();
            self::assertStringContainsString('nx-empty', $page, $path);
            self::assertStringContainsString(htmlspecialchars($title, ENT_QUOTES), $page, $path);
        }
        self::assertStringContainsString('<tr class="nx-empty-row"><td colspan="7">', $this->get('/admin/coupons')->body());
        self::assertStringContainsString('href="/admin/coupons/create"', $this->get('/admin/coupons')->body());

        // Staff without the permission do not get the create action.
        $this->actingAs($this->staffWith(['products.view']));
        self::assertStringNotContainsString('<a class="btn btn-primary btn-sm" href="/admin/coupons/create"', $this->get('/admin/coupons')->body());
    }

    public function testTransactionsListOnlyTheAccountsOwnRows(): void
    {
        $alice = $this->createUser();
        $bob = $this->createUser();
        $invoice = $this->makeInvoice($alice, 'RE-TX-1', 'paid');
        $now = $this->clock()->nowString();
        $this->db->insert('nx_transactions', ['invoice_id' => $invoice, 'user_id' => $alice->id, 'gateway' => 'stripe', 'type' => 'payment', 'status' => 'completed', 'amount' => 1190, 'currency' => 'EUR', 'reference' => 'pi_alice', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('nx_transactions', ['invoice_id' => $invoice, 'user_id' => $alice->id, 'gateway' => 'stripe', 'type' => 'refund', 'status' => 'completed', 'amount' => 190, 'currency' => 'EUR', 'reference' => 're_alice', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('nx_transactions', ['user_id' => $bob->id, 'gateway' => 'paypal', 'type' => 'payment', 'status' => 'completed', 'amount' => 777, 'currency' => 'EUR', 'reference' => 'pp_bob', 'created_at' => $now, 'updated_at' => $now]);

        self::assertTrue($this->get('/transactions')->isRedirect(), 'Sign-in required.');
        $this->actingAs($alice);
        $page = $this->get('/transactions')->body();
        self::assertStringContainsString('href="/invoices/' . $invoice . '">RE-TX-1</a>', $page);
        self::assertStringContainsString('−', $page, 'Refunds are shown as negative amounts.');
        self::assertStringNotContainsString('7,77', $page);
        self::assertStringNotContainsString('7.77', $page);
        self::assertStringNotContainsString('nx-empty', $page);
    }
}
