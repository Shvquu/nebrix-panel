<?php

declare(strict_types=1);

namespace Nebrix\Shell;

/**
 * The one place that knows where the customer's wallet lives. Templates
 * use wallet_url() (TwigExtension), PHP code these constants; the sidebar
 * entry in CustomerNavigation and the palette command in
 * layouts/customer.twig follow them.
 */
final class WalletLink
{
    public const URL = '/wallet';

    /** The credit top-up form of the wallet page. */
    public const TOP_UP_URL = '/wallet#top-up';
}
