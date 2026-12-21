<?php

declare(strict_types=1);

/*
 * Schema of all runtime settings that administrators manage in the admin
 * panel. Values are stored in nx_settings; defaults apply until changed.
 *
 * Types: string, text, int, bool, email, url, color, select (with options),
 * list (multi-select with options). "secret" values are encrypted at rest and
 * never sent back to the browser.
 */

$languages = ['en' => 'English', 'de' => 'Deutsch'];
$currencies = ['EUR' => 'EUR – Euro', 'USD' => 'USD – US Dollar', 'GBP' => 'GBP – Pound Sterling', 'CHF' => 'CHF – Swiss Franc'];

$settings = [
    // ---------------------------------------------------------------- general
    'general.company_name' => ['group' => 'general', 'type' => 'string', 'default' => 'Nebrix', 'label' => 'Company name', 'rules' => 'required|string|max:150'],
    'general.company_address' => ['group' => 'general', 'type' => 'text', 'default' => '', 'label' => 'Company address', 'help' => 'Shown on invoices and in e-mail footers.'],
    'general.company_email' => ['group' => 'general', 'type' => 'email', 'default' => '', 'label' => 'Contact e-mail'],
    'general.company_phone' => ['group' => 'general', 'type' => 'string', 'default' => '', 'label' => 'Contact phone', 'rules' => 'nullable|string|max:50'],
    'general.company_tax_id' => ['group' => 'general', 'type' => 'string', 'default' => '', 'label' => 'VAT / tax ID', 'rules' => 'nullable|string|max:50'],
    'general.support_email' => ['group' => 'general', 'type' => 'email', 'default' => '', 'label' => 'Support e-mail'],
    'general.website_url' => ['group' => 'general', 'type' => 'url', 'default' => '', 'label' => 'Website URL'],
    'general.default_language' => ['group' => 'general', 'type' => 'select', 'default' => 'en', 'label' => 'Default language', 'options' => $languages],
    'general.available_languages' => ['group' => 'general', 'type' => 'list', 'default' => ['en', 'de'], 'label' => 'Available languages', 'options' => $languages],
    'general.default_currency' => ['group' => 'general', 'type' => 'select', 'default' => 'EUR', 'label' => 'Default currency', 'options' => $currencies],
    'general.timezone' => ['group' => 'general', 'type' => 'string', 'default' => 'Europe/Berlin', 'label' => 'Time zone', 'rules' => 'required|timezone'],
    'general.date_format' => ['group' => 'general', 'type' => 'select', 'default' => 'd.m.Y', 'label' => 'Date format', 'options' => ['d.m.Y' => '31.12.2026', 'Y-m-d' => '2026-12-31', 'm/d/Y' => '12/31/2026', 'd/m/Y' => '31/12/2026']],
    'general.time_format' => ['group' => 'general', 'type' => 'select', 'default' => 'H:i', 'label' => 'Time format', 'options' => ['H:i' => '23:59', 'h:i A' => '11:59 PM']],
    'general.terms_url' => ['group' => 'general', 'type' => 'url', 'default' => '', 'label' => 'Terms and conditions URL', 'help' => 'External address; not needed when the terms are written under Configuration → Legal texts.'],
    'general.privacy_url' => ['group' => 'general', 'type' => 'url', 'default' => '', 'label' => 'Privacy policy URL', 'help' => 'External address; not needed when the privacy policy is written under Configuration → Legal texts.'],
    'general.imprint_url' => ['group' => 'general', 'type' => 'url', 'default' => '', 'label' => 'Imprint URL', 'help' => 'External address; not needed when the imprint is written under Configuration → Legal texts.'],
    // Own legal pages (/impressum, /datenschutz, /agb, /zahlungsarten, /widerruf), edited under Admin → Configuration → Legal texts
    // (not on a settings page). A text replaces the external address above.
    'legal.imprint_text' => ['group' => 'legal', 'type' => 'text', 'default' => '', 'label' => 'Imprint'],
    'legal.privacy_text' => ['group' => 'legal', 'type' => 'text', 'default' => '', 'label' => 'Privacy policy'],
    'legal.terms_text' => ['group' => 'legal', 'type' => 'text', 'default' => '', 'label' => 'Terms and conditions'],
    'legal.payment_text' => ['group' => 'legal', 'type' => 'text', 'default' => '', 'label' => 'Payment methods'],
    'legal.withdrawal_text' => ['group' => 'legal', 'type' => 'text', 'default' => '', 'label' => 'Cancellation policy'],
    // Game server locations from Pterodactyl (Admin → Sales → Locations; not on a settings page).
    'locations.pterodactyl_sync' => ['group' => 'locations', 'type' => 'bool', 'default' => false, 'label' => 'Take over game server locations from Pterodactyl'],

    // ------------------------------------------------- registration & security
    'auth.registration_enabled' => ['group' => 'auth', 'type' => 'bool', 'default' => true, 'label' => 'Allow new customer registrations'],
    'auth.login_enabled' => ['group' => 'auth', 'type' => 'bool', 'default' => true, 'label' => 'Allow customer logins', 'help' => 'Staff can always log in.'],
    'auth.require_email_verification' => ['group' => 'auth', 'type' => 'bool', 'default' => true, 'label' => 'Require e-mail verification'],
    'auth.require_legal_acceptance' => ['group' => 'auth', 'type' => 'bool', 'default' => true, 'label' => 'Require acceptance of terms and privacy policy at registration'],
    'auth.staff_require_2fa' => ['group' => 'auth', 'type' => 'bool', 'default' => false, 'label' => 'Require two-factor authentication for staff'],
    'auth.max_login_attempts' => ['group' => 'auth', 'type' => 'int', 'default' => 5, 'label' => 'Failed logins before lockout', 'rules' => 'required|int|min:3|max:50'],
    'auth.lockout_minutes' => ['group' => 'auth', 'type' => 'int', 'default' => 15, 'label' => 'Lockout duration (minutes)', 'rules' => 'required|int|min:1|max:1440'],
    'auth.captcha_provider' => ['group' => 'auth', 'type' => 'select', 'default' => 'none', 'label' => 'CAPTCHA on registration and password reset', 'options' => ['none' => 'Off', 'hcaptcha' => 'hCaptcha', 'turnstile' => 'Cloudflare Turnstile'], 'help' => 'Loads the provider\'s script on these pages; the token is verified server-side.'],
    'auth.captcha_site_key' => ['group' => 'auth', 'type' => 'string', 'default' => '', 'label' => 'CAPTCHA site key', 'rules' => 'nullable|string|max:100|regex:/^[A-Za-z0-9_-]*$/'],
    'auth.captcha_secret' => ['group' => 'auth', 'type' => 'string', 'default' => null, 'label' => 'CAPTCHA secret key', 'secret' => true, 'rules' => 'nullable|string|max:255'],

    // --------------------------------------------------------------- invoices
    'invoice.seller_street' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'Street and number', 'rules' => 'nullable|string|max:150'],
    'invoice.seller_postcode' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'Postcode', 'rules' => 'nullable|string|max:20'],
    'invoice.seller_city' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'City', 'rules' => 'nullable|string|max:100'],
    'invoice.seller_vat_id' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'VAT ID (USt-IdNr.)', 'rules' => 'nullable|string|max:20|regex:/^([A-Z]{2}[A-Z0-9]{2,12})?$/'],
    'invoice.seller_tax_number' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'Tax number (Steuernummer)', 'help' => 'Needed when there is no VAT ID (e.g. small business).', 'rules' => 'nullable|string|max:30'],
    'invoice.contact_name' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'Contact person for invoices', 'help' => 'Together with the contact e-mail and phone (General) required for e-invoices (XRechnung).', 'rules' => 'nullable|string|max:100'],
    'invoice.bank_account_holder' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'Account holder', 'rules' => 'nullable|string|max:100'],
    'invoice.bank_iban' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'IBAN (for bank transfers)', 'rules' => 'nullable|string|max:34|regex:/^([A-Z]{2}[0-9]{2}[A-Z0-9]{10,30})?$/'],
    'invoice.bank_bic' => ['group' => 'invoice', 'type' => 'string', 'default' => '', 'label' => 'BIC', 'rules' => 'nullable|string|max:11|regex:/^([A-Z0-9]{8}([A-Z0-9]{3})?)?$/'],
    'invoice.footer' => ['group' => 'invoice', 'type' => 'text', 'default' => '', 'label' => 'Invoice footer', 'help' => 'E.g. commercial register, managing directors, court of registration.'],
    'invoice.e_invoice_b2b' => ['group' => 'invoice', 'type' => 'bool', 'default' => true, 'label' => 'Attach e-invoices (XRechnung) for business customers', 'help' => 'Customers with a company name or VAT ID receive the XML file in addition to the PDF.'],

    // ------------------------------------------------------------------ taxes
    'tax.home_country' => ['group' => 'tax', 'type' => 'string', 'default' => 'DE', 'label' => 'Country of the business (ISO code)', 'rules' => 'required|country'],
    'tax.small_business' => ['group' => 'tax', 'type' => 'bool', 'default' => false, 'label' => 'Small business (§ 19 UStG): no VAT on invoices', 'help' => 'Invoices show 0 % VAT and the note below. Not the same as a sole proprietorship – ask your tax advisor.'],
    'tax.small_business_note' => ['group' => 'tax', 'type' => 'string', 'default' => 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', 'label' => 'Note on invoices (small business)', 'rules' => 'nullable|string|max:255'],
    'tax.reverse_charge' => ['group' => 'tax', 'type' => 'bool', 'default' => true, 'label' => 'Reverse charge for EU business customers', 'help' => 'Customers from another EU country with a VAT ID verified through VIES are invoiced without VAT.'],
    'tax.reverse_charge_note' => ['group' => 'tax', 'type' => 'string', 'default' => 'Steuerschuldnerschaft des Leistungsempfängers (Reverse Charge).', 'label' => 'Note on invoices (reverse charge)', 'rules' => 'nullable|string|max:255'],
    'tax.oss' => ['group' => 'tax', 'type' => 'bool', 'default' => false, 'label' => 'OSS: VAT rate of the customer\'s country for EU private customers', 'help' => 'Enable when your EU-wide B2C sales exceed the threshold (10,000 EUR) or you opted in to OSS.'],
    'tax.rate_overrides' => ['group' => 'tax', 'type' => 'text', 'default' => '', 'label' => 'Standard rate overrides (one per line, e.g. EE=2400 for 24 %)', 'help' => 'The built-in EU standard rates were current in November 2026; correct changed rates here (basis points).', 'rules' => 'nullable|string|max:2000|regex:/^([A-Za-z]{2}=\d{1,4}\s*)*$/'],
    'tax.non_eu_exempt' => ['group' => 'tax', 'type' => 'bool', 'default' => false, 'label' => 'No VAT for customers outside the EU', 'help' => 'Services to customers in third countries are usually not taxable in the EU; check registration duties abroad.'],
    'tax.non_eu_note' => ['group' => 'tax', 'type' => 'string', 'default' => 'Nicht im Inland steuerbare Leistung.', 'label' => 'Note on invoices (outside the EU)', 'rules' => 'nullable|string|max:255'],

    // ---------------------------------------------------------------- billing
    'billing.invoice_prefix' => ['group' => 'billing', 'type' => 'string', 'default' => 'NX-', 'label' => 'Invoice number prefix', 'rules' => 'nullable|regex:/^[A-Za-z0-9-]{0,10}$/'],
    'billing.credit_note_prefix' => ['group' => 'billing', 'type' => 'string', 'default' => 'RK-', 'label' => 'Number prefix for cancellation and correction documents', 'rules' => 'nullable|regex:/^[A-Za-z0-9-]{0,10}$/'],
    'billing.order_prefix' => ['group' => 'billing', 'type' => 'string', 'default' => 'ORD-', 'label' => 'Order number prefix', 'rules' => 'nullable|regex:/^[A-Za-z0-9-]{0,10}$/'],
    'billing.invoice_due_days' => ['group' => 'billing', 'type' => 'int', 'default' => 7, 'label' => 'Invoice payment term (days)', 'rules' => 'required|int|min:0|max:90'],
    'billing.renewal_notice_days' => ['group' => 'billing', 'type' => 'int', 'default' => 7, 'label' => 'Create renewal invoices … days before due date', 'rules' => 'required|int|min:1|max:60'],
    'billing.suspend_grace_days' => ['group' => 'billing', 'type' => 'int', 'default' => 1, 'label' => 'Suspend unpaid services … days after due date', 'rules' => 'required|int|min:0|max:60'],
    'billing.terminate_after_days' => ['group' => 'billing', 'type' => 'int', 'default' => 0, 'label' => 'Terminate suspended services after … days (0 = never automatically)', 'help' => 'Termination deletes the customer\'s server/account on the remote system. Leave at 0 to terminate manually.', 'rules' => 'required|int|min:0|max:365'],
    'billing.auto_pay_credit' => ['group' => 'billing', 'type' => 'bool', 'default' => true, 'label' => 'Pay renewal invoices automatically from account credit', 'help' => 'Paid on the due date. Customers can switch this off in their profile. Requires "Allow paying invoices with account credit".'],
    'billing.reminder_offsets' => ['group' => 'billing', 'type' => 'string', 'default' => '-3,1', 'label' => 'Payment reminders (days relative to the due date)', 'help' => 'Comma-separated, e.g. "-3,1" = 3 days before and 1 day after the due date. Empty = no reminders. Services are suspended after the grace period above.', 'rules' => 'nullable|string|max:30|regex:/^(-?\d{1,2}(,\s*-?\d{1,2}){0,4})?$/'],
    'billing.supported_currencies' => ['group' => 'billing', 'type' => 'list', 'default' => ['EUR'], 'label' => 'Supported currencies', 'options' => $currencies],

    // --------------------------------------------------------------- branding
    'branding.logo_path' => ['group' => 'branding_files', 'type' => 'string', 'default' => '', 'label' => 'Logo'],
    'branding.favicon_path' => ['group' => 'branding_files', 'type' => 'string', 'default' => '', 'label' => 'Favicon'],
    'branding.primary_color' => ['group' => 'branding', 'type' => 'color', 'default' => '#7545f5', 'label' => 'Primary color'],
    'branding.secondary_color' => ['group' => 'branding', 'type' => 'color', 'default' => '#0d1221', 'label' => 'Secondary color'],
    'branding.accent_color' => ['group' => 'branding', 'type' => 'color', 'default' => '#20c8e8', 'label' => 'Accent color'],
    'branding.default_theme' => ['group' => 'branding', 'type' => 'select', 'default' => 'system', 'label' => 'Default theme', 'options' => ['system' => 'Follow the device setting', 'light' => 'Light', 'dark' => 'Dark']],
    'branding.login_headline' => ['group' => 'branding', 'type' => 'string', 'default' => 'Welcome to Nebrix', 'label' => 'Login page headline', 'rules' => 'nullable|string|max:120'],
    'branding.login_subtitle' => ['group' => 'branding', 'type' => 'string', 'default' => 'Manage your servers, storage and services in one place.', 'label' => 'Login page subtitle', 'rules' => 'nullable|string|max:255'],
    'branding.dashboard_welcome' => ['group' => 'branding', 'type' => 'text', 'default' => '', 'label' => 'Customer dashboard notice', 'help' => 'Optional plain-text notice shown on every customer dashboard.'],
    'branding.email_header_color' => ['group' => 'branding', 'type' => 'color', 'default' => '#7545f5', 'label' => 'E-mail header color'],
    'branding.email_footer' => ['group' => 'branding', 'type' => 'text', 'default' => '', 'label' => 'E-mail footer text'],

    // ------------------------------------------------------------ public website
    'website.enabled' => ['group' => 'website', 'type' => 'bool', 'default' => true, 'label' => 'Show the public website at the start page', 'help' => 'Off: the start page leads to the sign-in page.'],
    'website.hero_title' => ['group' => 'website', 'type' => 'string', 'default' => '', 'label' => 'Headline of the start page (empty = default text)', 'rules' => 'nullable|string|max:120', 'help' => 'Words between *asterisks* are highlighted in the brand color.'],
    'website.hero_text' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Text below the headline (empty = default text)', 'rules' => 'nullable|string|max:400'],
    'website.about_text' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Text of the "About us" page', 'rules' => 'nullable|string|max:5000', 'help' => 'Plain text; blank lines start a new paragraph. Empty = the page is not shown.'],
    'website.show_features' => ['group' => 'website', 'type' => 'bool', 'default' => true, 'label' => 'Show the feature highlights'],
    'website.show_partner' => ['group' => 'website', 'type' => 'bool', 'default' => true, 'label' => 'Show the partner and API section'],
    'website.benefits_vserver' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the vServer page', 'rules' => 'nullable|string|max:3000', 'help' => 'One advantage per line: Title | Text. Only write what you really offer.'],
    'website.benefits_kvm' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the KVM page', 'rules' => 'nullable|string|max:3000'],
    'website.benefits_dedicated' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the dedicated server page', 'rules' => 'nullable|string|max:3000'],
    'website.benefits_gameserver' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the game server page', 'rules' => 'nullable|string|max:3000'],
    'website.benefits_teamspeak' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the TeamSpeak page', 'rules' => 'nullable|string|max:3000'],
    'website.benefits_webhosting' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the webhosting page', 'rules' => 'nullable|string|max:3000'],
    'website.benefits_domains' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the domain page', 'rules' => 'nullable|string|max:3000'],
    'website.benefits_email' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the e-mail hosting page', 'rules' => 'nullable|string|max:3000'],
    'website.benefits_cloud' => ['group' => 'website', 'type' => 'text', 'default' => '', 'label' => 'Advantages on the cloud storage page', 'rules' => 'nullable|string|max:3000'],
    'website.trustpilot_domain' => ['group' => 'website', 'type' => 'string', 'default' => '', 'label' => 'Trustpilot: your domain as listed on Trustpilot', 'rules' => 'nullable|hostname', 'help' => 'e.g. nebrix.net – shows the review section with links to your Trustpilot page.'],
    'website.trustpilot_business_unit' => ['group' => 'website', 'type' => 'string', 'default' => '', 'label' => 'Trustpilot: business unit ID (optional, for the TrustBox widget)', 'rules' => 'nullable|regex:/^[a-f0-9]{24}$/', 'help' => 'From the TrustBox code in your Trustpilot business account (data-businessunit-id). The widget is only loaded after the visitor agrees (privacy).'],
    'website.trustpilot_template' => ['group' => 'website', 'type' => 'string', 'default' => '', 'label' => 'Trustpilot: TrustBox template ID', 'rules' => 'nullable|regex:/^[a-f0-9]{24}$/', 'help' => 'data-template-id from the TrustBox code.'],

    // ------------------------------------------------------------------ e-mail
    'mail.enabled' => ['group' => 'mail', 'type' => 'bool', 'default' => false, 'label' => 'Send e-mails via SMTP', 'help' => 'When disabled, e-mails are written to the application log instead.'],
    'mail.host' => ['group' => 'mail', 'type' => 'string', 'default' => '', 'label' => 'SMTP host', 'rules' => 'nullable|hostname'],
    'mail.port' => ['group' => 'mail', 'type' => 'int', 'default' => 587, 'label' => 'SMTP port', 'rules' => 'required|int|min:1|max:65535'],
    'mail.encryption' => ['group' => 'mail', 'type' => 'select', 'default' => 'tls', 'label' => 'Encryption', 'options' => ['tls' => 'STARTTLS', 'ssl' => 'SMTPS (implicit TLS)', 'none' => 'None (not recommended)']],
    'mail.verify_tls' => ['group' => 'mail', 'type' => 'bool', 'default' => true, 'label' => 'Verify the TLS certificate of the SMTP server', 'help' => 'Only switch this off for a mail server on this machine (host localhost or 127.0.0.1) with a self-signed certificate, e.g. Plesk without a domain certificate.'],
    'mail.username' => ['group' => 'mail', 'type' => 'string', 'default' => '', 'label' => 'SMTP username', 'rules' => 'nullable|string|max:255'],
    'mail.password' => ['group' => 'mail', 'type' => 'string', 'default' => null, 'label' => 'SMTP password', 'secret' => true, 'rules' => 'nullable|string|max:500'],
    'mail.from_address' => ['group' => 'mail', 'type' => 'email', 'default' => '', 'label' => 'Sender address'],
    'mail.from_name' => ['group' => 'mail', 'type' => 'string', 'default' => 'Nebrix', 'label' => 'Sender name', 'rules' => 'nullable|string|max:100'],

    // --------------------------------------------------------------- payments
    'payments.paypal.enabled' => ['group' => 'payments_paypal', 'type' => 'bool', 'default' => false, 'label' => 'Enable PayPal'],
    'payments.paypal.mode' => ['group' => 'payments_paypal', 'type' => 'select', 'default' => 'sandbox', 'label' => 'Mode', 'options' => ['sandbox' => 'Sandbox', 'live' => 'Live']],
    'payments.paypal.client_id' => ['group' => 'payments_paypal', 'type' => 'string', 'default' => '', 'label' => 'Client ID', 'rules' => 'nullable|string|max:255'],
    'payments.paypal.client_secret' => ['group' => 'payments_paypal', 'type' => 'string', 'default' => null, 'label' => 'Client secret', 'secret' => true, 'rules' => 'nullable|string|max:255'],
    'payments.paypal.webhook_id' => ['group' => 'payments_paypal', 'type' => 'string', 'default' => '', 'label' => 'Webhook ID', 'help' => 'Required for webhook signature verification.', 'rules' => 'nullable|alpha_dash|max:64'],

    'payments.stripe.enabled' => ['group' => 'payments_stripe', 'type' => 'bool', 'default' => false, 'label' => 'Enable Stripe'],
    'payments.stripe.mode' => ['group' => 'payments_stripe', 'type' => 'select', 'default' => 'test', 'label' => 'Mode', 'options' => ['test' => 'Test mode', 'live' => 'Live']],
    'payments.stripe.publishable_key' => ['group' => 'payments_stripe', 'type' => 'string', 'default' => '', 'label' => 'Publishable key', 'rules' => 'nullable|regex:/^(pk_(test|live)_[A-Za-z0-9]+)?$/'],
    'payments.stripe.secret_key' => ['group' => 'payments_stripe', 'type' => 'string', 'default' => null, 'label' => 'Secret key', 'secret' => true, 'rules' => 'nullable|regex:/^(sk|rk)_(test|live)_[A-Za-z0-9]+$/'],
    'payments.stripe.webhook_secret' => ['group' => 'payments_stripe', 'type' => 'string', 'default' => null, 'label' => 'Webhook signing secret', 'secret' => true, 'rules' => 'nullable|regex:/^whsec_[A-Za-z0-9]+$/'],

    'payments.credit.enabled' => ['group' => 'payments_credit', 'type' => 'bool', 'default' => true, 'label' => 'Allow paying invoices with account credit'],

    // ------------------------------------------------------- refer a friend
    'referral.enabled' => ['group' => 'referral', 'type' => 'bool', 'default' => false, 'label' => 'Enable "Refer a friend"', 'help' => 'Customers get a personal link. When a referred customer has paid an order with real money (not credit) and the holding period has passed, the referrer receives account credit.'],
    'referral.reward' => ['group' => 'referral', 'type' => 'string', 'default' => '5.00', 'label' => 'Reward for the referrer (credit in the default currency)', 'rules' => 'required|regex:/^\\d{1,5}([.,]\\d{1,2})?$/', 'help' => 'Keep reward and welcome credit together below the minimum amount – otherwise referring yourself with a second account pays off.'],
    'referral.welcome' => ['group' => 'referral', 'type' => 'string', 'default' => '0', 'label' => 'Welcome credit for the referred customer (0 = none)', 'rules' => 'required|regex:/^\\d{1,5}([.,]\\d{1,2})?$/'],
    'referral.min_amount' => ['group' => 'referral', 'type' => 'string', 'default' => '10.00', 'label' => 'Minimum net amount of the qualifying invoice', 'rules' => 'required|regex:/^\\d{1,5}([.,]\\d{1,2})?$/', 'help' => 'Compared in the default currency; invoices in other currencies only qualify when the minimum is 0.'],
    'referral.holding_days' => ['group' => 'referral', 'type' => 'int', 'default' => 14, 'label' => 'Holding period after payment (days)', 'rules' => 'required|int|min:0|max:180', 'help' => 'The reward is credited only if the payment has not been refunded by then (covers the withdrawal period).'],
    'referral.monthly_limit' => ['group' => 'referral', 'type' => 'int', 'default' => 10, 'label' => 'Maximum rewards per referrer and month', 'rules' => 'required|int|min:1|max:1000'],

    // ----------------------------------------------------------------- system
    'system.maintenance_mode' => ['group' => 'system', 'type' => 'bool', 'default' => false, 'label' => 'Maintenance mode', 'help' => 'Customers see a maintenance page; staff with admin access can still sign in.'],
    'system.maintenance_message' => ['group' => 'system', 'type' => 'text', 'default' => 'We are performing scheduled maintenance. Please check back shortly.', 'label' => 'Maintenance message'],
    'system.debug_logging' => ['group' => 'system', 'type' => 'bool', 'default' => false, 'label' => 'Verbose (debug) logging', 'help' => 'Writes detailed integration logs. Error details are never shown to visitors.'],
    'system.integration_log_retention_days' => ['group' => 'system', 'type' => 'int', 'default' => 30, 'label' => 'Keep integration logs for … days', 'rules' => 'required|int|min:1|max:365'],
    'system.login_history_retention_days' => ['group' => 'system', 'type' => 'int', 'default' => 180, 'label' => 'Keep login history for … days', 'rules' => 'required|int|min:7|max:3650'],
    'system.tickets_enabled' => ['group' => 'system', 'type' => 'bool', 'default' => true, 'label' => 'Enable support tickets'],

    // ---------------------------------------------------------------- REST API
    'api.enabled' => ['group' => 'api', 'type' => 'bool', 'default' => false, 'label' => 'Enable the REST API', 'help' => 'Token-authenticated JSON API under /api/v1 (documentation: /developers, machine-readable: /api/v1/openapi.json).'],
    'api.customer_tokens' => ['group' => 'api', 'type' => 'bool', 'default' => true, 'label' => 'Customers may create API tokens', 'help' => 'When disabled, only staff tokens work.'],
    'api.rate_limit' => ['group' => 'api', 'type' => 'int', 'default' => 120, 'label' => 'Requests per minute and user (all tokens together)', 'rules' => 'required|int|min:10|max:6000'],
    'api.mcp_enabled' => ['group' => 'api', 'type' => 'bool', 'default' => false, 'label' => 'Enable the MCP server for AI assistants', 'help' => 'Endpoints /mcp/read and /mcp/write (Model Context Protocol) with the same API tokens; requires the REST API. Write tools need a confirmation.'],
    // ---------------------------------------------------------------- discord
    'discord.enabled' => ['group' => 'discord', 'type' => 'bool', 'default' => false, 'label' => 'Customers can link their Discord account', 'help' => 'Uses Discord OAuth2 (scope "identify", plus "guilds.join" when customers are added to the server). Register the redirect URI shown below in the Discord developer portal.'],
    'discord.client_id' => ['group' => 'discord', 'type' => 'string', 'default' => '', 'label' => 'Application (client) ID', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord.client_secret' => ['group' => 'discord', 'type' => 'string', 'default' => null, 'label' => 'Client secret', 'secret' => true, 'rules' => 'nullable|string|max:100'],
    'discord.bot_token' => ['group' => 'discord', 'type' => 'string', 'default' => null, 'label' => 'Bot token (for joining the server and roles)', 'secret' => true, 'rules' => 'nullable|string|max:120', 'help' => 'The bot must be on the server with the permissions "Create Invite" and "Manage Roles"; its role must be above the roles it assigns.'],
    'discord.guild_id' => ['group' => 'discord', 'type' => 'string', 'default' => '', 'label' => 'Server (guild) ID', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord.join_guild' => ['group' => 'discord', 'type' => 'bool', 'default' => true, 'label' => 'Add customers to the server when they link their account'],
    'discord.role_linked' => ['group' => 'discord', 'type' => 'string', 'default' => '', 'label' => 'Role for linked customers (role ID)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord.role_active' => ['group' => 'discord', 'type' => 'string', 'default' => '', 'label' => 'Role for customers with an active service (role ID)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord.invite_url' => ['group' => 'discord', 'type' => 'url', 'default' => '', 'label' => 'Invite link to the server', 'rules' => 'nullable|url|max:200|regex:#^https://(discord\.gg|discord\.com/invite)/[A-Za-z0-9-]+$#'],
];

// Further areas keep their settings in config/settings/<area>.php (same format).
foreach (glob(__DIR__ . '/settings/*.php') ?: [] as $file) {
    $settings += require $file;
}

return $settings;
