<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Dashboard\BulkActions;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\RateLimiter;
use Nebrix\Security\ValidationException;

/**
 * Bulk actions: start/stop/restart several services, pay several open
 * invoices with account credit. Every item is checked on its own
 * (BulkActions); the per-item results are shown on the list after the
 * redirect.
 */
final class BulkController extends Controller
{
    public const SERVICE_RESULTS = 'dash_bulk_services';
    public const INVOICE_RESULTS = 'dash_bulk_invoices';

    public function __construct(
        private readonly BulkActions $bulk,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function services(Request $request): Response
    {
        $user = $this->user($request);
        $ids = self::ids($request->input('services'));
        if ($ids === []) {
            $this->flash($request, 'error', 'Please select at least one service.');

            return $this->redirect('/services');
        }
        if (!$this->limiter->attempt('dash-bulk-services:' . $user->id, 10, 300)) {
            $this->flash($request, 'error', 'Too many bulk actions. Please wait a few minutes.');

            return $this->redirect('/services');
        }
        try {
            $results = $this->bulk->services($user, $request->string('action'), $ids, $request->clientIp());
        } catch (ValidationException $exception) {
            $this->flash($request, 'error', $exception->first());

            return $this->redirect('/services');
        }
        $request->session()->flash(self::SERVICE_RESULTS, $results);
        $this->summary($request, $results);

        return $this->redirect('/services');
    }

    public function invoices(Request $request): Response
    {
        $user = $this->user($request);
        $ids = self::ids($request->input('invoices'));
        if ($ids === []) {
            $this->flash($request, 'error', 'Please select at least one invoice.');

            return $this->redirect('/invoices');
        }
        // The limit of single payments: one attempt per bulk payment.
        if (!$this->limiter->attempt('payment-start:' . $user->id, 20, 3600)) {
            $this->flash($request, 'error', 'Too many payment attempts. Please try again later.');

            return $this->redirect('/invoices');
        }
        $results = $this->bulk->payWithCredit($user, $ids);
        $request->session()->flash(self::INVOICE_RESULTS, $results);
        $this->summary($request, $results);

        return $this->redirect('/invoices');
    }

    /**
     * @param list<array{id: int, name: string, result: string, message: string}> $results
     */
    private function summary(Request $request, array $results): void
    {
        $done = count(array_filter($results, static fn (array $r): bool => $r['result'] === 'done'));
        if ($done === count($results)) {
            $this->flash($request, 'success', 'The bulk action has been carried out for all selected items.');
        } elseif ($done > 0) {
            $this->flash($request, 'warning', 'The bulk action has been carried out only partly. See the results below.');
        } else {
            $this->flash($request, 'error', 'The bulk action could not be carried out. See the results below.');
        }
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $ids = [];
        foreach ($value as $id) {
            if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
