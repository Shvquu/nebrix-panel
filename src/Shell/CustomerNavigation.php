<?php

declare(strict_types=1);

namespace Nebrix\Shell;

use Nebrix\Catalog\ProductCategory;

/**
 * Navigation of the customer area: the sidebar groups OVERVIEW, PRODUCTS,
 * FINANCES, SUPPORT and ACCOUNT, the "Order" menu of the top bar (store
 * groups) and the staff entry of the profile menu. The conditions are the
 * ones the previous hand-written sidebar used; every href of that sidebar
 * is still present (tests/Unit/Shell/CustomerNavigationTest.php).
 *
 * "Wallet" leads to the wallet page (/wallet, phase 5.4); the credit top-up
 * on the invoice page (/invoices#top-up) keeps working for old links.
 * "Settings" is the account settings page (language, theme, auto-pay)
 * since phase 5.8.
 */
final class CustomerNavigation extends Navigation
{
    protected function definition(): array
    {
        $groups = [
            ['key' => 'overview', 'label' => 'Overview', 'items' => [
                ['label' => 'Dashboard', 'href' => '/dashboard', 'icon' => 'layout-dashboard'],
            ]],
            ['key' => 'products', 'label' => 'Products', 'items' => [
                ['label' => 'My services', 'href' => '/services', 'icon' => 'server'],
                ['label' => 'Orders', 'href' => '/orders', 'icon' => 'package'],
            ]],
            ['key' => 'finances', 'label' => 'Finances', 'items' => [
                ['label' => 'Wallet', 'href' => WalletLink::URL, 'icon' => 'wallet', 'match' => 'exact'],
                ['label' => 'Invoices', 'href' => '/invoices', 'icon' => 'receipt'],
                ['label' => 'Transactions', 'href' => '/transactions', 'icon' => 'arrow-left-right'],
                ['label' => 'Payment methods', 'href' => '/account/payment-methods', 'icon' => 'credit-card', 'when' => $this->setting('payments.stripe.saved_methods') && $this->setting('payments.stripe.enabled')],
                ['label' => 'Gift cards', 'href' => '/account/gift-cards', 'icon' => 'gift', 'when' => $this->setting('giftcard.enabled')],
            ]],
            ['key' => 'support', 'label' => 'Support', 'items' => [
                ['label' => 'Support tickets', 'href' => '/tickets', 'icon' => 'life-buoy', 'when' => $this->setting('system.tickets_enabled')],
                ['label' => 'Help center', 'href' => '/help', 'icon' => 'book-open', 'when' => $this->setting('support.help_center_enabled')],
                ['label' => 'System status', 'href' => '/status', 'icon' => 'activity'],
            ]],
            ['key' => 'account', 'label' => 'Account', 'items' => [
                ['label' => 'Profile', 'href' => '/account/profile', 'icon' => 'user'],
                ['label' => 'Settings', 'href' => '/account/settings', 'icon' => 'settings'],
                ['label' => 'Security', 'href' => '/account/security', 'icon' => 'shield-check'],
                ['label' => 'Team', 'href' => '/account/team', 'icon' => 'users'],
                ['label' => 'Notifications', 'href' => '/notifications', 'icon' => 'bell'],
                ['label' => 'SSH keys', 'href' => '/account/ssh-keys', 'icon' => 'key-round'],
                ['label' => 'E-mail settings', 'href' => '/account/notifications', 'icon' => 'mail'],
                ['label' => 'Newsletter & reviews', 'href' => '/account/communication', 'icon' => 'mail', 'when' => $this->setting('newsletter.enabled') || $this->setting('reviews.enabled')],
                ['label' => 'API access', 'href' => '/account/api-tokens', 'icon' => 'code', 'when' => $this->setting('api.enabled') && ($this->setting('api.customer_tokens') || $this->can('admin.access'))],
                ['label' => 'Referral program', 'href' => '/account/referrals', 'icon' => 'gift', 'when' => $this->setting('referral.enabled')],
                ['label' => 'Partner program', 'href' => '/account/partner', 'icon' => 'coins', 'when' => $this->setting('partner.enabled') && $this->setting('referral.enabled')],
            ]],
        ];

        $order = [];
        foreach (ProductCategory::groups() as $key => $group) {
            $order[] = ['label' => $group['label'], 'href' => '/store?group=' . $key, 'icon' => $group['icon'], 'match' => ['query' => 'group=' . $key]];
        }
        $groups[] = ['key' => 'order', 'label' => 'Order now', 'placement' => self::PLACEMENT_TOPBAR, 'items' => $order];
        $groups[] = ['key' => 'staff', 'label' => 'Staff', 'placement' => self::PLACEMENT_MENU, 'when' => $this->can('admin.access'), 'items' => [
            ['label' => 'Administration', 'href' => '/admin', 'icon' => 'shield-check', 'match' => 'none'],
        ]];

        return $groups;
    }
}
