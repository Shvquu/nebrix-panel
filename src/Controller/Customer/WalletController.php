<?php

declare(strict_types=1);

namespace Nebrix\Controller\Customer;

use Nebrix\Billing\CreditService;
use Nebrix\Billing\InvoiceRepository;
use Nebrix\Core\Clock;
use Nebrix\Finance\GiftCards\GiftCardService;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Payment\PaymentMethodRepository;
use Nebrix\Payment\Stripe\StripeGateway;
use Nebrix\Repository\UserRepository;
use Nebrix\Settings\SettingsRepository;

/**
 * Customer area → Wallet: the account credit in one place. The balance and
 * the complete ledger (nx_credit_ledger, paginated), the credit top-up form
 * (POST /invoices/top-up, unchanged), gift card redemption (POST
 * /account/gift-cards/redeem, unchanged), a summary of the saved-method
 * automatic payment and the customer's switch "pay renewals from my credit"
 * (nx_users.auto_pay_credit, which the profile form also writes).
 *
 * The page only re-arranges existing functionality: no money moves here;
 * every balance change keeps going through CreditService inside a
 * transaction with a row lock, and payment states come from the verified
 * gateway code paths only.
 */
final class WalletController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(
        private readonly CreditService $credit,
        private readonly InvoiceRepository $invoices,
        private readonly SettingsRepository $settings,
        private readonly UserRepository $users,
        private readonly PaymentMethodRepository $methods,
        private readonly StripeGateway $stripe,
        private readonly GiftCardService $giftCards,
        private readonly Clock $clock,
    ) {
    }

    public function show(Request $request): Response
    {
        $user = $this->user($request);
        $page = $this->page($request);
        $ledger = $this->credit->historyPaginated($user->id, $page, self::PER_PAGE);
        $creditEnabled = $this->settings->bool('payments.credit.enabled');
        $savedMethods = $this->stripe->savedMethodsEnabled();

        return $this->render($request, 'customer/wallet.twig', [
            'balance' => $this->credit->balance($user->id),
            'currency' => $this->settings->string('general.default_currency') ?: 'EUR',
            'summary' => $this->credit->summary($user->id, $this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s')),
            'ledger' => $ledger['items'],
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => $ledger['total'],
            'credit_enabled' => $creditEnabled,
            'open_top_ups' => $creditEnabled ? $this->invoices->openTopUpsFor($user->id) : [],
            // The switch is only offered when the automatic credit payment is switched on by the operator.
            'auto_pay_available' => $this->autoPayAvailable(),
            'auto_pay_credit' => (int) ($user->attribute('auto_pay_credit') ?? 1) === 1,
            'saved_methods_enabled' => $savedMethods,
            'auto_pay_saved' => $savedMethods && (int) ($user->attribute('auto_pay_saved') ?? 0) === 1,
            'default_method' => $savedMethods ? $this->methods->defaultFor($user->id) : null,
            'gift_cards_enabled' => $this->giftCards->redeemEnabled(),
        ]);
    }

    /**
     * Switch "pay renewal invoices automatically from my credit" (the same
     * nx_users.auto_pay_credit flag as on the profile page; audit-logged).
     */
    public function autoPay(Request $request): Response
    {
        $user = $this->user($request);
        if (!$this->autoPayAvailable()) {
            $this->flash($request, 'error', 'Automatic payment from account credit is not available.');

            return $this->redirect('/wallet');
        }
        $enable = $request->input('auto_pay_credit') !== null;
        $this->users->update($user->id, ['auto_pay_credit' => $enable ? 1 : 0]);
        $this->audit($request, $enable ? 'wallet.auto_pay_credit_on' : 'wallet.auto_pay_credit_off', 'user', $user->id);
        $this->flash($request, 'success', $enable ? 'Renewal invoices are now paid from your account credit.' : 'Renewal invoices are no longer paid from your account credit.');

        return $this->redirect('/wallet');
    }

    private function autoPayAvailable(): bool
    {
        return $this->settings->bool('billing.auto_pay_credit') && $this->settings->bool('payments.credit.enabled');
    }
}
