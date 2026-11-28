<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Billing\FraudCheck;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;

/**
 * Orders and gift card purchases held by the fraud check: staff approve
 * (the order is set up / the gift card code is issued and e-mailed) or
 * reject them (nothing is set up or issued; a refund is issued through the
 * payment).
 */
final class FraudReviewController extends Controller
{
    public function __construct(private readonly FraudCheck $fraud)
    {
    }

    public function index(Request $request): Response
    {
        $this->authorize($request, Permission::ORDERS_VIEW);

        return $this->render($request, 'admin/fraud/index.twig', ['orders' => $this->fraud->queue(), 'gift_cards' => $this->fraud->giftCardQueue()]);
    }

    public function approve(Request $request, int $id): Response
    {
        return $this->decide($request, $id, true);
    }

    public function reject(Request $request, int $id): Response
    {
        return $this->decide($request, $id, false);
    }

    public function approveGiftCard(Request $request, int $id): Response
    {
        return $this->decideGiftCard($request, $id, true);
    }

    public function rejectGiftCard(Request $request, int $id): Response
    {
        return $this->decideGiftCard($request, $id, false);
    }

    private function decide(Request $request, int $id, bool $approve): Response
    {
        $this->authorize($request, Permission::ORDERS_MANAGE);
        if (!$this->fraud->decide($id, $approve, $this->user($request)->id)) {
            $this->flash($request, 'error', 'This order is not waiting for review.');

            return $this->redirect('/admin/orders/review');
        }
        $this->audit($request, $approve ? 'order.fraud_approved' : 'order.fraud_rejected', 'order', $id);
        $this->flash($request, 'success', $approve ? 'The order has been approved and is being set up.' : 'The order has been rejected. Refund the payment under Payments if necessary.');

        return $this->redirect('/admin/orders/review');
    }

    private function decideGiftCard(Request $request, int $id, bool $approve): Response
    {
        $this->authorize($request, Permission::ORDERS_MANAGE);
        if (!$this->fraud->decideGiftCard($id, $approve, $this->user($request)->id)) {
            $this->flash($request, 'error', 'This gift card purchase is not waiting for review.');

            return $this->redirect('/admin/orders/review');
        }
        $this->audit($request, $approve ? 'gift_card.fraud_approved' : 'gift_card.fraud_rejected', 'invoice', $id);
        $this->flash($request, 'success', $approve ? 'The gift card purchase has been approved; the code has been e-mailed to the buyer.' : 'The gift card purchase has been rejected; no code was issued. Refund the payment under Payments.');

        return $this->redirect('/admin/orders/review');
    }
}
