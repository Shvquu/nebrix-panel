<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Finance;

use Nebrix\Auth\User;
use Nebrix\Billing\TransactionRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\ShellTestHelpers;

/**
 * The customer's transaction list (/transactions): type filter, counts,
 * pagination and the repository behind it.
 */
final class TransactionListTest extends FeatureTestCase
{
    use ShellTestHelpers;

    private function transaction(User $user, string $type, int $amount, ?int $invoice = null, string $status = 'completed'): int
    {
        $now = $this->clock()->nowString();

        return $this->db->insert('nx_transactions', ['invoice_id' => $invoice, 'user_id' => $user->id, 'gateway' => 'stripe', 'type' => $type, 'status' => $status, 'amount' => $amount, 'currency' => 'EUR', 'reference' => bin2hex(random_bytes(6)), 'created_at' => $now, 'updated_at' => $now]);
    }

    public function testTypeFilterCountsAndPagination(): void
    {
        $alice = $this->createUser();
        $bob = $this->createUser();
        $invoice = $this->makeInvoice($alice, 'RE-TL-1', 'paid');
        for ($i = 0; $i < 27; $i++) {
            $this->transaction($alice, 'payment', 1000 + $i, $invoice);
        }
        $this->transaction($alice, 'refund', 250, $invoice);
        $this->transaction($bob, 'refund', 777);
        $this->actingAs($alice);

        $page = $this->get('/transactions')->body();
        self::assertStringContainsString('<a href="/transactions" aria-current="page">All <span class="ui-tabs__count">28</span></a>', $page);
        self::assertStringContainsString('href="?type=payment">Payments <span class="ui-tabs__count">27</span>', $page);
        self::assertStringContainsString('href="?type=refund">Refunds <span class="ui-tabs__count">1</span>', $page);
        self::assertStringContainsString('rel="next"', $page, '28 rows: a second page.');
        self::assertStringContainsString('aria-current="page"><span class="sr-only">Page 1 of 2</span>', $page);
        self::assertStringContainsString('href="/invoices/' . $invoice . '">RE-TL-1</a>', $page);
        self::assertStringNotContainsString('7,77', $page, 'Other accounts are never listed.');

        $refunds = $this->get('/transactions', ['type' => 'refund'])->body();
        self::assertStringContainsString('href="?type=refund" aria-current="page"', $refunds);
        self::assertStringContainsString('−', $refunds);
        self::assertStringContainsString('2.50', $refunds);
        self::assertStringNotContainsString('rel="next"', $refunds);
        self::assertSame(1, substr_count($refunds, '<tr>') - 1, 'One refund row (the header row aside).');

        $second = $this->get('/transactions', ['page' => '2'])->body();
        self::assertStringContainsString('rel="prev"', $second);
        self::assertSame(3, substr_count($second, '<tr>') - 1, '28 rows, 25 per page: 3 on page two.');

        // An unknown type is ignored, not an error; a filtered empty list offers the way back.
        self::assertSame(200, $this->get('/transactions', ['type' => 'chargeback'])->status());
        $this->actingAs($bob);
        $empty = $this->get('/transactions', ['type' => 'payment'])->body();
        self::assertStringContainsString('No payments yet.', $empty);
        self::assertStringContainsString('href="/transactions"', $empty);
    }

    public function testRepositoryListsOnlyTheAccountsRows(): void
    {
        $alice = $this->createUser();
        $bob = $this->createUser();
        $foreign = $this->makeInvoice($bob, 'RE-TL-BOB', 'paid');
        // A transaction of Alice that references Bob's invoice (never happens, but the join must not leak the number).
        $this->transaction($alice, 'payment', 100, $foreign);
        $this->transaction($alice, 'refund', 50);
        $this->transaction($bob, 'payment', 999, $foreign);

        $repository = $this->app->container()->get(TransactionRepository::class);
        $result = $repository->paginateForUser($alice->id, null, 1, 25);
        self::assertSame(2, $result['total']);
        self::assertSame(['payment' => 1, 'refund' => 1], $result['counts']);
        self::assertNull($result['items'][1]['invoice_number'], 'The invoice number is joined only for the same account.');
        self::assertSame(['refund'], array_column($repository->paginateForUser($alice->id, 'refund', 1, 25)['items'], 'type'));
        self::assertSame(0, $repository->paginateForUser($alice->id, 'refund', 2, 25)['items'] === [] ? 0 : 1);
        self::assertSame([50, 100], array_map('intval', array_column($repository->recentForUser($alice->id, 5), 'amount')));
        self::assertSame([999], array_map('intval', array_column($repository->recentForUser($bob->id), 'amount')));
    }
}
