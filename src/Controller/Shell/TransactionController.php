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
 * team members see their own account only. The list can be narrowed to
 * payments or refunds (?type=payment|refund) and is paginated.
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
        $type = $request->query('type');
        $type = is_string($type) && in_array($type, TransactionRepository::TYPES, true) ? $type : null;
        $result = $this->transactions->paginateForUser($user->id, $type, $page, self::PER_PAGE);

        return $this->render($request, 'customer/transactions.twig', [
            'transactions' => $result['items'],
            'type' => $type,
            'counts' => $result['counts'],
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => $result['total'],
        ]);
    }
}
