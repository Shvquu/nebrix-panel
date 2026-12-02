<?php

declare(strict_types=1);

namespace Nebrix\Shell;

/**
 * The one place that knows where the customer's wallet lives. Templates
 * use wallet_url() (TwigExtension); until the wallet page exists the link
 * leads to the credit top-up on the invoice page. Switching to /wallet is
 * a one-line change here (the sidebar entry in CustomerNavigation and the
 * palette command in layouts/customer.twig follow it).
 */
final class WalletLink
{
    public const URL = '/invoices#top-up';

    /** The top-up form (same page while the wallet lives on the invoice page). */
    public const TOP_UP_URL = '/invoices#top-up';
}
