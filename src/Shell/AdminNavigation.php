<?php

declare(strict_types=1);

namespace Nebrix\Shell;

/**
 * Navigation of the administration – the list and the permission
 * conditions of the former hand-written sidebar of layouts/admin.twig.
 */
final class AdminNavigation extends Navigation
{
    protected function definition(): array
    {
        return [
            ['key' => 'overview', 'label' => 'Overview', 'items' => [
                ['label' => 'Dashboard', 'href' => '/admin', 'icon' => 'layout-dashboard', 'match' => 'exact'],
                ['label' => 'Customers', 'href' => '/admin/customers', 'icon' => 'users', 'when' => $this->can('customers.view')],
                ['label' => 'Referrals', 'href' => '/admin/referrals', 'icon' => 'gift', 'when' => $this->can('customers.view') && $this->setting('referral.enabled')],
                ['label' => 'Customer groups', 'href' => '/admin/customer-groups', 'icon' => 'layout-grid', 'when' => $this->can('customer_groups.manage')],
                ['label' => 'Services', 'href' => '/admin/services', 'icon' => 'server', 'when' => $this->can('services.view')],
                ['label' => 'Cancellations', 'href' => '/admin/cancellations', 'icon' => 'circle-x', 'when' => $this->can('services.view')],
                ['label' => 'Add-ons to set up', 'href' => '/admin/addon-queue', 'icon' => 'list', 'when' => $this->can('services.view')],
            ]],
            ['key' => 'support', 'label' => 'Support', 'items' => [
                ['label' => 'Support tickets', 'href' => '/admin/tickets', 'icon' => 'life-buoy', 'when' => $this->can('tickets.view')],
                ['label' => 'Canned responses', 'href' => '/admin/canned-responses', 'icon' => 'message-circle', 'when' => $this->can('canned_responses.manage')],
                ['label' => 'Help center', 'href' => '/admin/help', 'icon' => 'book-open', 'when' => $this->can('help_center.manage')],
                ['label' => 'Status page', 'href' => '/admin/status', 'icon' => 'activity', 'when' => $this->can('status.manage')],
            ]],
            ['key' => 'sales', 'label' => 'Sales', 'items' => [
                ['label' => 'Products', 'href' => '/admin/products', 'icon' => 'box', 'when' => $this->can('products.view')],
                ['label' => 'Games', 'href' => '/admin/games', 'icon' => 'gamepad-2', 'when' => $this->can('products.view')],
                ['label' => 'Locations', 'href' => '/admin/locations', 'icon' => 'globe', 'when' => $this->can('products.view')],
                ['label' => 'Coupons', 'href' => '/admin/coupons', 'icon' => 'tag', 'when' => $this->can('products.view')],
                ['label' => 'Sales campaigns', 'href' => '/admin/sales', 'icon' => 'percent', 'when' => $this->can('products.view')],
                ['label' => 'Bundles', 'href' => '/admin/bundles', 'icon' => 'layers', 'when' => $this->can('products.view')],
                ['label' => 'Add-ons', 'href' => '/admin/addons', 'icon' => 'plug', 'when' => $this->can('products.view')],
                ['label' => 'Orders', 'href' => '/admin/orders', 'icon' => 'shopping-cart', 'when' => $this->can('orders.view')],
                ['label' => 'Order review', 'href' => '/admin/orders/review', 'icon' => 'shield', 'when' => $this->can('orders.view') && $this->setting('fraud.enabled')],
                ['label' => 'Invoices', 'href' => '/admin/invoices', 'icon' => 'receipt', 'when' => $this->can('invoices.view')],
                ['label' => 'Transactions', 'href' => '/admin/transactions', 'icon' => 'arrow-left-right', 'when' => $this->can('transactions.view')],
                ['label' => 'Payment events', 'href' => '/admin/payments/webhooks', 'icon' => 'bell', 'when' => $this->can('transactions.view')],
            ]],
            ['key' => 'marketing', 'label' => 'Marketing', 'items' => [
                ['label' => 'Landing pages', 'href' => '/admin/landing-pages', 'icon' => 'layers', 'when' => $this->can('content.view')],
                ['label' => 'Blog', 'href' => '/admin/blog', 'icon' => 'file-text', 'when' => $this->can('content.view')],
                ['label' => 'Changelog', 'href' => '/admin/changelog', 'icon' => 'list', 'when' => $this->can('content.view')],
                ['label' => 'Newsletter', 'href' => '/admin/newsletter', 'icon' => 'mail', 'when' => $this->can('newsletter.view')],
                ['label' => 'WhatsApp posts', 'href' => '/admin/whatsapp', 'icon' => 'message-circle', 'when' => $this->can('whatsapp.post') && $this->setting('whatsapp.post_drafts') && $this->setting('whatsapp.invite_url')],
                ['label' => 'AI text studio', 'href' => '/admin/ai', 'icon' => 'sparkles', 'when' => $this->can('ai.use') && $this->setting('ai.enabled')],
            ]],
            ['key' => 'discord', 'label' => 'Discord', 'items' => [
                ['label' => 'Discord bot', 'href' => '/admin/discord', 'icon' => 'message-circle', 'match' => 'exact', 'when' => $this->can('discord.manage')],
                ['label' => 'Tickets in Discord', 'href' => '/admin/discord/tickets', 'icon' => 'life-buoy', 'when' => $this->can('discord.manage')],
                ['label' => 'Giveaways', 'href' => '/admin/discord/giveaways', 'icon' => 'gift', 'when' => $this->can('discord.manage')],
                ['label' => 'Role panels', 'href' => '/admin/discord/role-panels', 'icon' => 'tag', 'when' => $this->can('discord.manage')],
                ['label' => 'Announcements', 'href' => '/admin/discord/announcements', 'icon' => 'bell', 'when' => $this->can('discord.manage')],
            ]],
            ['key' => 'finance', 'label' => 'Finance', 'items' => [
                ['label' => 'Bank transfers', 'href' => '/admin/bank', 'icon' => 'wallet', 'when' => $this->can('bank.import')],
                ['label' => 'Accounting export', 'href' => '/admin/accounting', 'icon' => 'database', 'when' => $this->can('accounting.export')],
                ['label' => 'Gift cards', 'href' => '/admin/gift-cards', 'icon' => 'gift', 'when' => $this->can('gift_cards.manage')],
                ['label' => 'Partners', 'href' => '/admin/partners', 'icon' => 'coins', 'when' => $this->can('partners.manage')],
                ['label' => 'Reseller tiers', 'href' => '/admin/tiers', 'icon' => 'trending-up', 'when' => $this->can('customer_groups.manage')],
                ['label' => 'Finance settings', 'href' => '/admin/settings/finance', 'icon' => 'settings', 'when' => $this->can('finance.settings')],
            ]],
            ['key' => 'infrastructure', 'label' => 'Infrastructure', 'items' => [
                ['label' => 'Integrations', 'href' => '/admin/integrations', 'icon' => 'plug', 'when' => $this->can('integrations.view')],
                ['label' => 'IP pools', 'href' => '/admin/ip-pools', 'icon' => 'network', 'when' => $this->can('integrations.view')],
                ['label' => 'Server templates', 'href' => '/admin/server-templates', 'icon' => 'hard-drive', 'when' => $this->can('products.view')],
                ['label' => 'Background jobs', 'href' => '/admin/jobs', 'icon' => 'cpu', 'when' => $this->can('jobs.view')],
            ]],
            ['key' => 'configuration', 'label' => 'Configuration', 'items' => [
                ['label' => 'General', 'href' => '/admin/settings/general', 'icon' => 'settings', 'when' => $this->can('settings.general')],
                ['label' => 'Legal texts', 'href' => '/admin/legal', 'icon' => 'file-text', 'when' => $this->can('settings.general')],
                ['label' => 'Branding', 'href' => '/admin/settings/branding', 'icon' => 'palette', 'when' => $this->can('settings.branding')],
                ['label' => 'Marketing', 'href' => '/admin/settings/marketing', 'icon' => 'trending-up', 'when' => $this->can('settings.branding')],
                ['label' => 'E-mail', 'href' => '/admin/settings/email', 'icon' => 'mail', 'when' => $this->can('settings.email')],
                ['label' => 'E-mail templates', 'href' => '/admin/mail-templates', 'icon' => 'file-text', 'when' => $this->can('mail_templates.manage')],
                ['label' => 'Payments', 'href' => '/admin/settings/payments', 'icon' => 'credit-card', 'when' => $this->can('payments.settings')],
                ['label' => 'System', 'href' => '/admin/settings/system', 'icon' => 'sliders-horizontal', 'when' => $this->can('settings.system')],
                ['label' => 'Performance', 'href' => '/admin/performance', 'icon' => 'activity', 'when' => $this->can('settings.system')],
            ]],
            ['key' => 'staff', 'label' => 'Staff & security', 'items' => [
                ['label' => 'Staff', 'href' => '/admin/staff', 'icon' => 'user', 'when' => $this->can('staff.view')],
                ['label' => 'Roles & permissions', 'href' => '/admin/roles', 'icon' => 'shield', 'when' => $this->can('roles.manage')],
                ['label' => 'Login history', 'href' => '/admin/login-history', 'icon' => 'clock', 'when' => $this->can('staff.view')],
                ['label' => 'Audit log', 'href' => '/admin/audit-log', 'icon' => 'list', 'when' => $this->can('audit.view')],
                ['label' => 'API tokens', 'href' => '/admin/api-tokens', 'icon' => 'code', 'when' => $this->can('api_tokens.manage')],
            ]],
        ];
    }
}
