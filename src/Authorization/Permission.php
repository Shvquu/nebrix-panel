<?php

declare(strict_types=1);

namespace Nebrix\Authorization;

/**
 * Catalog of all permissions. Adding a permission here makes it assignable
 * to roles in Admin → Staff → Roles.
 */
final class Permission
{
    public const ADMIN_ACCESS = 'admin.access';
    public const DASHBOARD_VIEW = 'dashboard.view';

    public const CUSTOMERS_VIEW = 'customers.view';
    public const CUSTOMERS_MANAGE = 'customers.manage';
    public const CUSTOMERS_DELETE = 'customers.delete';
    public const CUSTOMERS_CREDIT = 'customers.credit';
    public const CUSTOMER_GROUPS_MANAGE = 'customer_groups.manage';

    public const PRODUCTS_VIEW = 'products.view';
    public const PRODUCTS_MANAGE = 'products.manage';

    public const ORDERS_VIEW = 'orders.view';
    public const ORDERS_MANAGE = 'orders.manage';
    public const INVOICES_VIEW = 'invoices.view';
    public const INVOICES_MANAGE = 'invoices.manage';
    public const TRANSACTIONS_VIEW = 'transactions.view';
    public const PAYMENTS_REFUND = 'payments.refund';
    public const PAYMENTS_SETTINGS = 'payments.settings';

    public const SERVICES_VIEW = 'services.view';
    public const SERVICES_MANAGE = 'services.manage';

    public const INTEGRATIONS_VIEW = 'integrations.view';
    public const INTEGRATIONS_MANAGE = 'integrations.manage';

    public const TICKETS_VIEW = 'tickets.view';
    public const TICKETS_REPLY = 'tickets.reply';
    public const TICKETS_MANAGE = 'tickets.manage';
    public const STATUS_MANAGE = 'status.manage';
    public const HELP_CENTER_MANAGE = 'help_center.manage';
    public const CANNED_RESPONSES_MANAGE = 'canned_responses.manage';

    public const SETTINGS_GENERAL = 'settings.general';
    public const SETTINGS_BRANDING = 'settings.branding';
    public const SETTINGS_EMAIL = 'settings.email';
    public const SETTINGS_SYSTEM = 'settings.system';
    public const MAIL_TEMPLATES_MANAGE = 'mail_templates.manage';

    public const STAFF_VIEW = 'staff.view';
    public const STAFF_MANAGE = 'staff.manage';
    public const ROLES_MANAGE = 'roles.manage';
    public const AUDIT_VIEW = 'audit.view';
    public const API_TOKENS_MANAGE = 'api_tokens.manage';

    public const JOBS_VIEW = 'jobs.view';
    public const JOBS_MANAGE = 'jobs.manage';

    public const CONTENT_VIEW = 'content.view';
    public const CONTENT_MANAGE = 'content.manage';
    public const NEWSLETTER_VIEW = 'newsletter.view';
    public const NEWSLETTER_MANAGE = 'newsletter.manage';
    public const NEWSLETTER_EXPORT = 'newsletter.export';
    public const AI_USE = 'ai.use';
    public const ACCOUNTING_EXPORT = 'accounting.export';
    public const BANK_IMPORT = 'bank.import';
    public const GIFT_CARDS_MANAGE = 'gift_cards.manage';
    public const PARTNERS_MANAGE = 'partners.manage';
    public const FINANCE_SETTINGS = 'finance.settings';
    public const DISCORD_MANAGE = 'discord.manage';
    public const WHATSAPP_POST = 'whatsapp.post';

    /**
     * @return array<string, array<string, string>> group => [permission => description]
     */
    public static function grouped(): array
    {
        return [
            'General' => [
                self::ADMIN_ACCESS => 'Access the administration area',
                self::DASHBOARD_VIEW => 'View the admin dashboard',
            ],
            'Customers' => [
                self::CUSTOMERS_VIEW => 'View customers',
                self::CUSTOMERS_MANAGE => 'Edit, suspend and reactivate customers',
                self::CUSTOMERS_DELETE => 'Close and anonymize customer accounts',
                self::CUSTOMERS_CREDIT => 'Adjust customer credit balances',
                self::CUSTOMER_GROUPS_MANAGE => 'Manage customer groups',
            ],
            'Catalog' => [
                self::PRODUCTS_VIEW => 'View products',
                self::PRODUCTS_MANAGE => 'Create, edit, archive and delete products',
            ],
            'Billing' => [
                self::ORDERS_VIEW => 'View orders',
                self::ORDERS_MANAGE => 'Cancel orders and mark them paid',
                self::INVOICES_VIEW => 'View invoices',
                self::INVOICES_MANAGE => 'Cancel invoices and record manual payments',
                self::TRANSACTIONS_VIEW => 'View transactions, payment logs and webhook events',
                self::PAYMENTS_REFUND => 'Issue refunds',
                self::PAYMENTS_SETTINGS => 'Configure payment providers',
            ],
            'Services' => [
                self::SERVICES_VIEW => 'View customer services',
                self::SERVICES_MANAGE => 'Suspend, unsuspend, terminate and re-provision services',
            ],
            'Integrations' => [
                self::INTEGRATIONS_VIEW => 'View integrations, health and logs',
                self::INTEGRATIONS_MANAGE => 'Add, edit and test integrations (credentials)',
            ],
            'Support' => [
                self::TICKETS_VIEW => 'View support tickets',
                self::TICKETS_REPLY => 'Reply to support tickets',
                self::TICKETS_MANAGE => 'Close, reopen and reassign tickets',
                self::STATUS_MANAGE => 'Manage the status page, incidents and maintenance announcements',
                self::HELP_CENTER_MANAGE => 'Manage help center categories and articles',
                self::CANNED_RESPONSES_MANAGE => 'Manage canned responses for ticket replies',
            ],
            'Settings' => [
                self::SETTINGS_GENERAL => 'Edit general, registration and billing settings',
                self::SETTINGS_BRANDING => 'Edit branding and design',
                self::SETTINGS_EMAIL => 'Edit SMTP settings and send test e-mails',
                self::SETTINGS_SYSTEM => 'Edit system settings (maintenance, logging)',
                self::MAIL_TEMPLATES_MANAGE => 'Edit e-mail templates',
            ],
            'Staff & Security' => [
                self::STAFF_VIEW => 'View staff accounts and login history',
                self::STAFF_MANAGE => 'Create and edit staff accounts',
                self::ROLES_MANAGE => 'Edit roles and permissions',
                self::AUDIT_VIEW => 'View the audit log',
                self::API_TOKENS_MANAGE => 'View and revoke the API tokens of all users',
            ],
            'System' => [
                self::JOBS_VIEW => 'View background jobs and scheduled tasks',
                self::JOBS_MANAGE => 'Retry and cancel background jobs',
            ],
            'Marketing' => [
                self::CONTENT_VIEW => 'View landing pages and blog posts, preview drafts',
                self::CONTENT_MANAGE => 'Create, edit, publish and delete landing pages and blog posts',
                self::NEWSLETTER_VIEW => 'View newsletter subscribers and campaigns',
                self::NEWSLETTER_MANAGE => 'Write and send newsletter campaigns, delete subscribers',
                self::NEWSLETTER_EXPORT => 'Export the newsletter subscriber list (CSV)',
                self::AI_USE => 'Generate text drafts with AI (OpenAI)',
                self::DISCORD_MANAGE => 'Configure the Discord bot, post announcements, run giveaways and role panels',
                self::WHATSAPP_POST => 'See the prepared WhatsApp posts and mark them as posted',
            ],
            'Finance' => [
                self::ACCOUNTING_EXPORT => 'Export accounting data (DATEV, CSV) and sync invoices to lexoffice',
                self::BANK_IMPORT => 'Import bank statements and assign bank transfers to invoices',
                self::GIFT_CARDS_MANAGE => 'Create, export and void gift cards',
                self::PARTNERS_MANAGE => 'Manage partners, approve and pay out commissions',
                self::FINANCE_SETTINGS => 'Edit accounting, bank import, gift card, partner and tier settings',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $all = [];
        foreach (self::grouped() as $permissions) {
            $all = array_merge($all, array_keys($permissions));
        }

        return $all;
    }

    /**
     * Default permission sets used when the roles are first created.
     *
     * @return array<string, list<string>>
     */
    public static function defaults(): array
    {
        $all = self::all();

        return [
            'admin' => array_values(array_diff($all, [self::ROLES_MANAGE])),
            'support' => [
                self::ADMIN_ACCESS, self::DASHBOARD_VIEW, self::CUSTOMERS_VIEW, self::SERVICES_VIEW,
                self::SERVICES_MANAGE, self::ORDERS_VIEW, self::INVOICES_VIEW, self::PRODUCTS_VIEW,
                self::INTEGRATIONS_VIEW, self::TICKETS_VIEW, self::TICKETS_REPLY, self::TICKETS_MANAGE, self::STATUS_MANAGE,
                self::HELP_CENTER_MANAGE, self::CANNED_RESPONSES_MANAGE, self::WHATSAPP_POST,
            ],
            'finance' => [
                self::ADMIN_ACCESS, self::DASHBOARD_VIEW, self::CUSTOMERS_VIEW, self::CUSTOMERS_CREDIT,
                self::ORDERS_VIEW, self::ORDERS_MANAGE, self::INVOICES_VIEW, self::INVOICES_MANAGE,
                self::TRANSACTIONS_VIEW, self::PAYMENTS_REFUND, self::PRODUCTS_VIEW, self::SERVICES_VIEW,
                self::ACCOUNTING_EXPORT, self::BANK_IMPORT, self::GIFT_CARDS_MANAGE, self::PARTNERS_MANAGE,
            ],
            'customer' => [],
        ];
    }
}
