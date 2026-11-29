<?php

declare(strict_types=1);

namespace Nebrix\Controller\Shell;

use Nebrix\Database\Connection;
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

    public function __construct(private readonly Connection $db)
    {
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $page = $this->page($request);
        $items = $this->db->fetchAll(
            'SELECT t.`id`, t.`invoice_id`, t.`gateway`, t.`type`, t.`status`, t.`amount`, t.`currency`, t.`created_at`, i.`number` AS invoice_number
               FROM `nx_transactions` t LEFT JOIN `nx_invoices` i ON i.`id` = t.`invoice_id` AND i.`user_id` = t.`user_id`
              WHERE t.`user_id` = ? ORDER BY t.`id` DESC LIMIT ? OFFSET ?',
            [$user->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE],
        );

        return $this->render($request, 'customer/transactions.twig', [
            'transactions' => $items,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_transactions` WHERE `user_id` = ?', [$user->id]),
        ]);
    }
}
