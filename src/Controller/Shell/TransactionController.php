<?php

declare(strict_types=1);

namespace Nebrix\Controller\Shell;

use Nebrix\Billing\TransactionRepository;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;

/**
 * Customer area: the account's payments and refunds (the menu entry
 * "Transactions"). Read-only and limited to the signed-in account's rows;
 * team members see their own account only.
 */
final class TransactionController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(private readonly TransactionRepository $transactions)
    {
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $page = $this->page($request);

        return $this->render($request, 'customer/transactions.twig', [
            'transactions' => $this->transactions->recentForUser($user->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => $this->transactions->countForUser($user->id),
        ]);
    }
}
