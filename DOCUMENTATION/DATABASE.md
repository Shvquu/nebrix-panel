# Database

Nebrix stores all state in one MariaDB/MySQL database (InnoDB, `utf8mb4_unicode_ci`, strict SQL mode). All tables use the prefix `nx_` so they can coexist with the tables of a RED-Host installation in the same database; the migrations never read, modify or drop tables without that prefix.

## Conventions

* Primary keys: `BIGINT UNSIGNED AUTO_INCREMENT` (`id`).
* Times: `DATETIME` in **UTC**; converted to the configured time zone only for display.
* Money: `BIGINT` in **minor units** (cents) plus an ISO-4217 `currency` column. Tax rates in basis points (`tax_rate_bp`, 1900 = 19 %).
* Secrets (`*_encrypted`, `credentials`, `secret` columns): libsodium ciphertext bound to the column/row context – unreadable without `APP_KEY`.
* Tokens (session IDs, password reset, e-mail verification, API tokens): only SHA-256 hashes are stored.
* JSON documents (`config`, `remote`, `payload`, `metadata`): `JSON`/`LONGTEXT` validated by the application.
* Foreign keys with `ON DELETE RESTRICT` for financial data and `SET NULL` for optional actor references.

## Migrations

```bash
php bin/nebrix migrate:status
```

```bash
php bin/nebrix migrate --pretend
```

```bash
php bin/nebrix migrate
```

* Files live in `database/migrations/` and are applied in file-name order. Applied migrations are recorded in `nx_migrations` (with a batch number).
* `migrate` takes a database lock (`GET_LOCK`), so two deployments cannot migrate concurrently.
* Migrations are **forward-only**: there are no down migrations, because DDL is not transactional in MySQL/MariaDB and a rollback could destroy data. Always take a backup before migrating (see below).
* Migrations use `CREATE TABLE IF NOT EXISTS` / column existence checks and can be re-run safely.

| Migration | Content |
|---|---|
| `000001_create_core_tables` | roles, role permissions (seeded with the default roles and permissions), customer groups, users, user tokens, sessions, rate limits, login history, audit log, settings, mail templates |
| `000002_create_catalog_and_billing_tables` | integrations, integration logs, products, orders, order items, services, invoices, invoice items, transactions, payment events, webhook events, credit ledger |
| `000003_create_jobs_and_support_tables` | jobs, scheduler runs, tickets, ticket messages |
| `000004_add_two_factor_replay_protection` | `nx_users.two_factor_last_slice` |
| `000005_create_sequences_table` | gap-free counters for invoice and order numbers |
| `000006_create_infrastructure_tables` | IP pools and addresses, console sessions, registrar contacts, legacy import mapping and history |
| `000007_create_api_tables` | API tokens (SHA-256 hashes) and idempotency records; permission `api_tokens.manage` |
| `000008_add_auto_payment_and_reminders` | automatic payment from credit (per customer), payment reminder tracking on invoices |
| `000009_localize_mail_templates` | e-mail template overrides per language |
| `000010_create_cancellations` | cancellations and withdrawals, cancellation date of services |
| `000011_add_tax_fields` | VAT ID check results on customers, tax treatment on invoices |
| `000012_add_invoice_documents` | correction documents, archive record of PDF/XML documents |
| `000013_add_portal_features` | support PIN, Discord links |
| `000014_add_coupons_and_referrals` | coupons, redemptions, referrals |
| `000015_add_service_changes` | upgrade groups, upgrades and downgrades |
| `000016_create_status_page` | status page components, incidents, updates; permission `status.manage` |
| `000017_create_hetzner_wipes` | queue of automatic Hetzner disk wipes |
| `000018_add_cache_and_location_evidence` | encrypted cache (`nx_cache`), payment country and location conflict on invoices |
| `000019_add_website_catalog` | product line and promotion columns on `nx_products`, `nx_product_price_history` (previous lowest price, § 11 PAngV), `promo_bp` on order items, `configuration` on service changes |
| `000020_create_sales` | global sales (`nx_sales`) and the sale of an order item (`nx_order_items.sale_id`) |
| `2026_11_30_000021_add_billing_cycles` | additional billing cycles of a product (`nx_products.billing_cycles`), price history per cycle (`nx_product_price_history.billing_cycle` + index), cycle chosen for the next term (`nx_services.next_billing_cycle`, `next_recurring_amount`) |
| `2026_11_30_000022_create_carts` | carts (`nx_carts`, `nx_cart_items`) |
| `2026_11_30_000023_create_bundles` | bundles (`nx_bundles`), applied bundle on `nx_orders` (`bundle_id`, `bundle_name`, `bundle_discount`) and the share per item (`nx_order_items.bundle_discount`) |
| `2026_11_30_000024_create_addons` | add-on catalog (`nx_addons`), booked add-ons (`nx_service_addons`), `addon_id` and `parent_item_id` on `nx_order_items` |
| `2026_11_30_000025_add_bundle_partners` | bundle of an order item (`nx_order_items.bundle_id`, `bundle_recurring`) and the bundle share of a service's recurring discount (`nx_services.bundle_discount`), so the discount ends when another service of the bundle ends |
| `2026_11_30_000030_create_marketing_content` | landing pages (`nx_landing_pages`), blog posts (`nx_blog_posts`); permissions `content.view`, `content.manage` for the Administrator role |
| `2026_11_30_000031_create_review_invitations` | marketing consents (`nx_marketing_consents`), sent review invitations (`nx_review_invitations`) |
| `2026_11_30_000032_create_newsletter` | newsletter subscribers, campaigns and deliveries (`nx_newsletter_subscribers`, `nx_newsletter_campaigns`, `nx_newsletter_deliveries`); permissions `newsletter.view`, `newsletter.manage`, `newsletter.export` for the Administrator role |
| `2026_11_30_000033_add_newsletter_pending_requests` | pending sign-up requests on `nx_newsletter_subscribers` (`pending_locale`, `pending_source`, `pending_consent_text`, `pending_requested_at`, `pending_requested_ip`): the consent evidence is only overwritten on confirmation |
| `2026_11_30_000040_create_help_center` | help center (`nx_help_categories`, `nx_help_articles`); permission `help_center.manage` for the Administrator and Support roles |
| `2026_11_30_000041_extend_support_tickets` | `nx_ticket_messages.source`, ticket attachments (`nx_ticket_attachments`), canned responses (`nx_canned_responses`), ratings (`nx_ticket_ratings`), inbound e-mail log (`nx_ticket_inbound_mails`); permission `canned_responses.manage` for the Administrator and Support roles |
| `2026_11_30_000042_create_notification_tables` | notification preferences (`nx_notification_preferences`), posted staff notifications (`nx_staff_notifications`), status page subscribers (`nx_status_subscribers`) |
| `2026_11_30_000050_create_ssh_keys` | customers' public SSH keys (`nx_ssh_keys`) |
| `2026_11_30_000051_create_server_templates` | server templates (`nx_server_templates`) and their products (`nx_server_template_products`) |
| `2026_11_30_000052_create_server_snapshot_tasks` | snapshot requests (`nx_server_snapshot_tasks`) |
| `2026_11_30_000053_add_ip_pool_rdns_and_addon_addresses` | `nx_ip_pools.rdns_integration_id` (Hetzner Robot for reverse DNS), `nx_ip_addresses.addon_key` (unique) and `guest_interface` |
| `2026_11_30_000054_add_snapshot_rollback_review` | rollback phases and staff re-check on `nx_server_snapshot_tasks` (`phase`, `restart`, `needs_review`, `reviewed_by`, `reviewed_at`): the configuration is reconciled after a rollback before the guest starts |
| `2026_11_30_000060_create_accounting_sync` | lexoffice transfer state (`nx_accounting_sync`); permissions `accounting.export`, `bank.import`, `gift_cards.manage`, `partners.manage` for the Administrator and Finance roles, `finance.settings` for the Administrator role |
| `2026_11_30_000061_create_bank_import_tables` | bank statement import (`nx_bank_imports`, `nx_bank_entries`, `nx_bank_csv_profiles`) |
| `2026_11_30_000062_create_gift_cards` | gift cards (`nx_gift_cards`) |
| `2026_11_30_000063_create_partner_program` | partner program (`nx_partners`, `nx_partner_commissions`, `nx_partner_payouts`) |
| `2026_11_30_000064_create_customer_tiers` | reseller tiers (`nx_tier_rules`, `nx_customer_tiers`) |
| `2026_11_30_000065_create_partner_suspensions` | suspension periods of partners (`nx_partner_suspensions`): invoices paid while a partner was suspended never earn a commission; open periods of partners suspended at migration time are backfilled from the audit log |
| `2026_11_30_000066_add_referral_review_columns` | `nx_referrals.reviewed_by`, `reviewed_at` (a referral approved after a review is not held again) |
| `2026_11_30_000070_create_saved_payment_methods` | saved Stripe payment methods (`nx_payment_methods`), automatic payment attempts and SEPA pre-notifications (`nx_autopay_attempts`), `stripe_customer_id` and `auto_pay_saved` on `nx_users` |
| `2026_11_30_000071_create_account_members` | team access (`nx_account_members`) |
| `2026_11_30_000072_add_order_fraud_review` | fraud check result and staff decision on `nx_orders` (`fraud_score`, `fraud_status`, `fraud_reasons`, `fraud_checked_at`, `fraud_reviewed_by`, `fraud_reviewed_at`) |
| `2026_11_30_000073_add_invoice_fraud_review` | fraud check of gift card purchases on `nx_invoices` (`fraud_score`, `fraud_status`, `fraud_reasons`, `fraud_checked_at`, `fraud_reviewed_by`, `fraud_reviewed_at`) |
| `2026_11_30_000080_create_games` | game catalog (`nx_games`: name, slug, descriptions, cover image, Pterodactyl egg/nest, Docker image, environment overrides, minimum resources, start notes, active flag); `game_id` on `nx_products`, `game_id`/`game_name` on `nx_order_items` and `nx_services` (`ON DELETE SET NULL`) |
| `2026_11_30_000090_create_ai_usage` | usage log of AI texts for staff (`nx_ai_usage`: user, provider, template, model, status, reserved/input/output tokens, request ID – no prompt or output text); permission `ai.use` for the admin role |
| `2026_11_30_000100_add_search_indexes` | indexes for the command palette search (users' names/company, service names, IP addresses, ticket subjects) and the virtual column `nx_services.search_host` |
| `2026_11_30_000101_create_user_notifications` | in-app notifications (`nx_user_notifications`: user, audience, type, text key + parameters, link, dedupe key, read time) and collector cursors (`nx_notification_cursors`) |
| `2026_11_30_000110` … `000112` (dashboard) | service nicknames, colors and tags (`nx_service_labels`), dashboard widget layout and dismissed onboarding per user (`nx_dashboard_preferences`) |
| `2026_11_30_000120` … `000124` (live) | stream slots (`nx_live_streams`, with `acquired_at` against fast takeovers), last known power state (`nx_service_live_state`), followed backup/restore tasks (`nx_service_tasks`), status query and mod settings on `nx_games` (`query_protocol`, `query_port_offset`, `mods_enabled`, `mod_loader`, `mod_game_version`), mods installed through the panel (`nx_service_mods`) |
| `2026_11_30_000130` … `000132` (performance) | shared cache table for the public catalog (`nx_public_cache`), covering index for revenue figures (`idx_nx_transactions_revenue`), daily Web Vitals histograms per route pattern (`nx_web_vitals`, no personal data) |
| `2026_11_30_000140` … `000142` (games2) | server software variants per game (`nx_game_variants`: game, integration, nest/egg, name, description, Docker image, mod loader, minimum memory, sort, default, active, available, synced time), `game_variant_id`/`game_variant_name` on `nx_order_items` and `nx_services` (`ON DELETE SET NULL`), software change requests (`nx_game_software_changes`) |
| `2026_11_30_000150_add_product_archive` | archive time of products (`nx_products.archived_at`: archived products stay for services and orders but are no longer orderable), indexes on `nx_service_changes.from_product_id` / `to_product_id` |

## Tables

### Identity and access
| Table | Purpose |
|---|---|
| `nx_roles` | Roles (`super_admin`, `admin`, `support`, `finance`, `customer`, custom staff roles). `is_system` roles cannot be deleted. |
| `nx_role_permissions` | Permission strings per role (catalog in `src/Authorization/Permission.php`). |
| `nx_customer_groups` | Discount (`discount_bp`, basis points) and the switches `can_order` / `can_manage_services`. |
| `nx_account_members` | Team access: owner, member (after acceptance), invited address, permissions (`services.view`, `services.manage`, `services.credentials`, `billing`), all or selected services, status `invited` / `active` / `revoked`, SHA-256 hash and expiry of the invitation token. |
| `nx_payment_methods` | Saved payment methods at Stripe: PaymentMethod and Customer ID, type (`card`, `sepa_debit`), brand, last four digits, expiry, country, SEPA mandate ID and reference, default flag, status (`active`, `inactive`, `removed`). No card numbers or IBANs. |
| `nx_autopay_attempts` | Automatic payments with saved methods: one row per charge attempt or SEPA pre-notification (unique per invoice, kind and attempt), PaymentIntent ID, status (`processing`, `retry`, `succeeded`, `failed`, `action_required`, `sent`), announced debit date, error code. |
| `nx_users` | Customers and staff. Unique `email`, `username`, `legacy_id`. Status `pending`, `active`, `suspended`, `closed`. Argon2id hash, encrypted 2FA secret, hashed recovery codes, credit balance (minor units), `auto_pay_credit` (renewals from credit, default on), VAT ID with VIES result (`vat_id_valid`: 1 valid, 0 invalid, `NULL` not checked; `vat_id_checked_at`, `vat_id_name`), support PIN (`support_pin`, encrypted). |
| `nx_user_tokens` | Hashed single-use tokens (password reset, e-mail verification) with expiry. |
| `nx_sessions` | Server-side sessions (hashed ID, user, IP, user agent, payload, last activity). |
| `nx_rate_limits` | Throttle counters (hashed key, hits, reset time). |
| `nx_cache` | Short-lived shared values (e.g. the PayPal access token): hashed key, value encrypted with `APP_KEY` and bound to its key, expiry; pruned daily. |
| `nx_login_history` | Successful and failed sign-ins (pruned after the retention period). |
| `nx_audit_log` | Append-only record of administrative and security-relevant actions. |
| `nx_api_tokens` | REST API personal access tokens: owner, name, SHA-256 hash (unique) and 8-character prefix of the token, scopes (JSON), optional IP allowlist, expiry, last use, revocation time. |
| `nx_api_idempotency` | Stored first responses of `POST` requests with an `Idempotency-Key` per token (key and request as SHA-256); pruned after 24 hours. |
| `nx_settings` | Admin settings (`key` → value). Secret settings are stored encrypted with the context `setting:<key>`. |
| `nx_mail_templates` | Customised e-mail templates per language, primary key (`key`, `locale`) (defaults live in `config/mail_templates.php` and `config/mail_templates_de.php`). |

### Catalog, orders and billing
| Table | Purpose |
|---|---|
| `nx_integrations` | Remote systems (type, name, encrypted credentials, health status). |
| `nx_integration_logs` | Request log per integration (method, path, status, duration; no secrets). |
| `nx_products` | Products with category, price and setup fee, billing cycle, tax rate, stock (`NULL` = unlimited), visibility, optional customer-group restriction, integration and provisioning configuration (JSON). `billing_cycles` (JSON) lists the additional billing cycles with their discount in basis points (`NULL` = only the own cycle); `nx_product_price_history.billing_cycle` keeps the list price per additional cycle (`NULL` = the product's own cycle). |
| `nx_orders`, `nx_order_items` | Orders with price snapshot (the product can change later without affecting existing orders). A bundle applied to the order is kept in `nx_orders.bundle_id`, `bundle_name`, `bundle_discount` and per item in `nx_order_items.bundle_discount` (part of `discount`). Add-ons ordered with a product are their own order items (`product_id` `NULL`, `addon_id`, `parent_item_id` → the item of the service). |
| `nx_services` | One row per provisioned item: status (`pending`, `provisioning`, `active`, `suspended`, `terminated`, `cancelled`, `failed`), billing cycle, `next_due_at`, `cancel_at` (end date after a cancellation – no renewals after it), remote identifiers (`external_id`, `remote` JSON), encrypted `credentials`. `order_item_id` is unique → one service per order item even if fulfilment runs twice. `next_billing_cycle` / `next_recurring_amount`: cycle and net price chosen by the customer for the next term (applied with the next renewal invoice). |
| `nx_carts`, `nx_cart_items` | One cart per customer (unique `user_id`, coupon code) and its items: product, billing cycle, order options as entered (secret values encrypted), configurator values, add-ons (ID → quantity). No prices are stored; carts are deleted after `orders.cart_retention_days` without change. |
| `nx_bundles` | Bundles: name, components (JSON list of products and/or categories), discount type (`percent` in basis points / `fixed` in minor units + `currency`), permanent or first period, validity, active flag. |
| `nx_addons` | Add-on catalog: kind (`ipv4`, `backup_storage`, `priority_support`, `custom`), net price per month and unit, setup fee, currency, tax rate, maximum quantity per service, offering products/categories, sort order, active flag. |
| `nx_service_addons` | Booked add-ons per service: snapshot of name, kind, quantity and prices, status (`pending_payment`, `pending`, `active`, `failed`, `removing`, `removed`, `cancelled`), fulfilment (`auto`, `manual`), details (JSON), order item or booking invoice (both unique), cancellation date and receipt time, activation and removal times. |
| `nx_invoices`, `nx_invoice_items` | Invoices of type `order`, `renewal`, `credit` (top-up), `addon` (add-ons booked later) or `gift_card` (bought gift cards, without VAT) with status `unpaid`, `paid`, `cancelled` or `refunded`, and correction documents of type `credit_note` (status `issued`, `reference_invoice_id` → corrected invoice). Tax treatment per invoice (`tax_category` S/AE/E/O, `tax_note`, `tax_country`), location evidence (`payment_country` reported by the payment provider; `location_conflict` 0 = none, 1 = contradicts `tax_country`, to be checked, 2 = checked by staff), billing snapshot, reminder tracking (`reminders_sent` = number of reminder levels sent, `last_reminder_at`) and the archive record (`archived_at`, `pdf_sha256`, `xml_sha256`). Partial refunds are tracked through the refund transactions. |
| `nx_status_components`, `nx_status_incidents`, `nx_status_incident_components`, `nx_status_updates` | Status page: components (state, group, optional integration, visibility), incidents and maintenance (type, impact, status, window, published, notification time), affected components and the timeline of updates. |
| `nx_service_changes` | Upgrades and downgrades: service, from/to product, direction, status (`pending_payment`, `scheduled`, `queued`, `completed`, `failed`, `cancelled`), renewal price before/after, prorated charge and its invoice (unique), date of a downgrade, error of a failed change. `nx_products.upgrade_group` groups the products a service can switch between; invoices of type `upgrade` carry the prorated difference. |
| `nx_coupons` | Coupon codes (unique, upper case): `type` percent (value in basis points) or fixed (value in minor units + `currency`), `duration` once/forever, optional product list, validity, total and per-customer limits, new-customers-only flag, `uses` counter. |
| `nx_coupon_redemptions` | One row per order that used a coupon (unique `order_id`) with the discount on the first invoice; removed again when the unpaid order is cancelled. The order keeps `coupon_id`, `coupon_code` and `coupon_discount`; `nx_order_items.recurring_discount` holds the discount that also applies to renewals (`NULL` for orders before coupons = same as `discount`). |
| `nx_referrals` | Refer a friend: referrer, referred customer (unique), status (`pending`, `review`, `qualified`, `rewarded`, `rejected`), qualifying invoice, booked reward and welcome credit, sign-up IP (removed after the login-history retention), note. `nx_users.referral_code` (unique, created on first use) and `nx_users.referred_by`. |
| `nx_discord_links` | Discord account per customer: Discord user ID (unique), user and display name, link time, roles the panel granted, server membership and last sync status. No OAuth tokens are stored. |
| `nx_cancellations` | Cancellations and withdrawals (`kind` ordinary/extraordinary/withdrawal) with reference, receipt time, the data entered (name, e-mail, customer reference, contract, reason, requested date), IP, linked user/service when known, status (`received`, `scheduled`, `completed`, `rejected`, `withdrawn`), effective date and staff processing. |
| `nx_transactions` | Payments and refunds. Unique `(gateway, type, reference)` → a provider payment/refund is recorded only once. Payments booked from a bank statement use the gateway `bank` and the reference `bank-<entry hash>`. |
| `nx_payment_events` | Immutable history of payment processing (e.g. `payment.completed`, `payment.failed`, `payment.amount_mismatch`, `payment.overpayment`, `payment.duplicate_ignored`, `payment.unknown_invoice`, `refund.completed`, `refund.invalid_amount`) with the raw provider data. |
| `nx_webhook_events` | Received webhooks; unique `(gateway, event_id)` for deduplication; processing status. |
| `nx_credit_ledger` | Every change of a customer's credit balance with the resulting balance, reason, reference and actor. |
| `nx_sequences` | Counters for invoice/order numbers (incremented inside the transaction with a row lock). |

### Infrastructure
| Table | Purpose |
|---|---|
| `nx_ip_pools`, `nx_ip_addresses` | IPv4 and IPv6 pools (the family follows from `network`) and their addresses in canonical form (`free`, `assigned`, `reserved`); unique `(pool_id, address)`. `nx_ip_pools.rdns_integration_id`: optional Hetzner Robot integration for reverse DNS of the pool's addresses. Additional (add-on) addresses carry `addon_key` (unique, `addon:<id>` or `manual:<token>`; `NULL` for the main address) and `guest_interface` (e.g. `net1`). |
| `nx_ssh_keys` | Customers' public SSH keys: user, name, type, bits, normalized OpenSSH line, SHA256 fingerprint (unique per user), creation and last use. Only public keys are stored. |
| `nx_server_templates`, `nx_server_template_products` | OS/app templates per Proxmox integration (name, description, icon, type `kvm`/`lxc`, source = template VM ID or `vztmpl` volume, optional cloud-init user, SSH keys on/off, sort order, active) and the products that offer them. |
| `nx_server_snapshot_tasks` | Snapshot requests per service: action (`create`, `rollback`, `delete`), snapshot name and description, status (`queued`, `running`, `done`, `failed`), Proxmox UPID, error, requester, times. |
| `nx_hetzner_wipes` | Automatic disk wipes of returned Hetzner servers: integration, server number, former service, state (`pending`, `booting`, `running`, `done`, `failed`), method, attempts, pinned rescue host keys, reset/start/end times, last error and the last lines of the wipe log. |
| `nx_console_sessions` | Single-use console tokens (SHA-256 hash), encrypted upstream target, expiry, use time; pruned after a day. |
| `nx_registrar_contacts` | Registrant contacts created at the registrar per customer and contact data hash. |
| `nx_legacy_map` | Imported RED-Host records → Nebrix entities (idempotent imports). |
| `nx_legacy_records` | Read-only payment and balance history from RED-Host. |

### Background processing and support
| Table | Purpose |
|---|---|
| `nx_jobs` | Job queue: type, JSON payload (e-mail contents are encrypted inside the payload and removed after delivery), status, attempts, `available_at`, `reserved_at`, `last_error`; unique `unique_key` for idempotent dispatch. |
| `nx_scheduler_runs` | Last run time, duration and result per scheduler task. |
| `nx_tickets`, `nx_ticket_messages` | Support tickets (optionally linked to one of the customer's services) and their messages (`is_staff` marks staff replies, `source` = `web`, `email` or `api`). |
| `nx_ticket_attachments` | Ticket attachments: ticket, message, uploader, staff flag, sanitized display name, random stored name below `storage/attachments` (unique), MIME type detected from the content, size, SHA-256. |
| `nx_ticket_ratings` | Satisfaction rating of a closed ticket (primary key `ticket_id` → one per ticket): rating 1–5, comment, owner. |
| `nx_ticket_inbound_mails` | Inbound e-mail replies: SHA-256 of the Message-ID (unique → each e-mail processed once), ticket, created message, status (`accepted` or the reason it was ignored). |
| `nx_canned_responses` | Canned responses for staff replies (title, body with placeholders, sort order, author). |
| `nx_help_categories`, `nx_help_articles` | Help center: categories (unique slug, sort order, published) and articles (category, slug unique per category, Markdown body, sort order, published, `helpful_yes`/`helpful_no` counters, authors, `published_at`). |
| `nx_notification_preferences` | Per customer and event: `email` and `discord` switches (primary key `user_id`, `event`). |
| `nx_staff_notifications` | Staff events already posted to the Discord channel (unique event key, kind, reference ID) – deduplication and cursor. |
| `nx_status_subscribers` | Status page subscribers: e-mail (unique), locale, SHA-256 of the confirmation token and its expiry, confirmation time, random salt of the unsubscribe token (HMAC with `APP_KEY`, the token itself is not stored). |
| `nx_migrations` | Applied migrations. |

### Marketing
| Table | Purpose |
|---|---|
| `nx_landing_pages` | Landing pages at `/{slug}` (unique): status `draft`/`published`, SEO title and meta description, hero, Markdown introduction, advantages, FAQ, product page and optional product line whose packages are shown, first publication, authors. |
| `nx_blog_posts` | Blog posts: unique slug, title, teaser, Markdown body, cover image (file name in `storage/uploads/marketing`), author name, status, `published_at` (UTC; in the future = scheduled). |
| `nx_marketing_consents` | Marketing consents per customer and purpose (unique; `review_invitation`): grant time, source (`registration`, `checkout`, `account`), truncated IP (IPv4 /24, IPv6 /48), the text agreed to, withdrawal time and channel. |
| `nx_review_invitations` | Sent review invitations – at most one per customer (unique `user_id`): first active service, SHA-256 of the opt-out token, send time. |
| `nx_newsletter_subscribers` | Newsletter subscribers: e-mail (unique), optional customer account, locale, status (`pending`, `confirmed`, `unsubscribed`), source (`website`, `account`), the text agreed to, SHA-256 of the confirmation token and its expiry, time and truncated IP of the request and of the confirmation, unsubscribe time. |
| `nx_newsletter_campaigns` | Campaigns: subject, Markdown body, audience (`all` or one language), status (`draft`, `sending`, `sent`, `cancelled`), recipient/queued/skipped counts, start and end. |
| `nx_newsletter_deliveries` | One row per campaign and subscriber (unique): status (`pending`, `queued`, `skipped`), SHA-256 of the unsubscribe token of that e-mail (unique), queue time. |

### Finance
| Table | Purpose |
|---|---|
| `nx_accounting_sync` | Transfer state per document and provider (`lexoffice`; unique `(provider, invoice_id)`): status (`pending`, `creating`, `created`, `synced`, `failed`), external voucher ID, PDF uploaded, attempts, last error. |
| `nx_bank_imports` | Imported bank statements: format (`camt053`, `csv`), CSV profile, file name, SHA-256 of the file (unique → each file once), account IBAN, statement ID, counts. The file itself is not stored. |
| `nx_bank_entries` | Statement entries: hash (unique → duplicate protection across imports), bank reference, booking/value date, direction (`credit`, `debit`), amount, currency, counterparty and IBAN, remittance, status (`matched`, `assigned`, `credited`, `review`, `ignored`, `debit`), review reason, invoice, transaction, staff processing. |
| `nx_bank_csv_profiles` | Saved CSV column mappings (unique name; delimiter, encoding, date format, decimal separator, columns). |
| `nx_gift_cards` | Gift cards: SHA-256 of the code (unique) and its last four characters only, batch, value, currency, status (`active`, `redeemed`, `void`), source (`admin`, `purchase`), purchase invoice (unique), buyer, expiry, note, redemption and voiding. |
| `nx_partners` | Partner per customer (primary key `user_id`): status (`active`, `suspended`, `ended`), terms version, consent time and IP, encrypted IBAN and account holder, BIC, last four IBAN characters. |
| `nx_partner_commissions` | Commission entries: partner, referral, invoice, kind (`accrual`, `adjustment`), unique accrual key (one accrual per invoice), net basis, rate, amount (negative for adjustments), status (`pending`, `payable`, `requested`, `paid`, `reversed`), payable from, payout. |
| `nx_partner_payouts` | Payouts: amount, status (`requested`, `approved`, `paid`, `rejected`), encrypted snapshot of the payout details, end-to-end reference (unique), approval/payment/rejection by staff, bank reference, SEPA export time. |
| `nx_tier_rules` | Reseller tier rules: name, customer group, metric (`revenue_12m`, `active_services`), threshold, rank, active flag. |
| `nx_customer_tiers` | Tier state per customer: current rule and group, metrics, last change, last downgrade, last evaluation. |

## Data retention

The daily `maintenance.cleanup` task deletes expired sessions, used/expired tokens, expired rate-limit counters, login history older than the configured retention (default 180 days), integration logs older than the configured retention (default 30 days), completed jobs older than 30 days, console sessions older than a day and API idempotency records older than 24 hours. The hourly `referrals.process` task removes the sign-up IP address of referrals older than the login-history retention. `carts.prune` (daily) deletes carts unchanged for `orders.cart_retention_days` (default 30), `newsletter.prune_unconfirmed` (daily) unconfirmed newsletter sign-ups 7 days after their link expired, `status.subscriptions_cleanup` (hourly) expired unconfirmed status page subscriptions. Unsubscribed newsletter addresses are kept with the withdrawal time as proof until staff delete them; account closure deletes the customer's marketing consents and newsletter subscription. Revoked and expired API tokens are kept (they are listed for the audit trail). Financial records (invoices, transactions, payment events, credit ledger) and the audit log are never deleted by the application.

Customer accounts are never hard-deleted because invoices and payments reference them. For erasure requests use Admin → Customers → *Close and anonymize* (permission `customers.delete`), which closes the account, ends its sessions and replaces personal data with placeholders while keeping the financial records required by statutory retention periods.

## Invoice archive

Issued invoice documents are generated once and stored unchanged in `storage/invoices/<year>/<number>-<id>.pdf` and `.xml` (`INVOICE_ARCHIVE_PATH`, Docker volume `invoices`). The SHA-256 of each file is stored on the invoice; a file whose hash no longer matches is refused instead of being served or silently regenerated. Under German law (§ 14b UStG, § 147 AO) invoices must be kept for 8 years (accounting records 10 years) in an unalterable form – keep the archive on durable storage, include it in every backup and do not delete or edit files in it.

## Backups and restore

Back up the database **and** `APP_KEY` (separately) – encrypted columns are useless without the key. Also back up `public/uploads/` (logo/favicon), the invoice archive (`storage/invoices`, see above), ticket attachments (`storage/attachments`, Docker volume `attachments`) and the marketing images (`storage/uploads/marketing`: blog covers and the social preview image – not on a volume of the shipped `docker-compose.yml`). The database only references these files by name.

```bash
mysqldump --single-transaction --routines --triggers --default-character-set=utf8mb4 nebrix | gzip > nebrix-$(date +%F).sql.gz
```

```bash
gunzip -c nebrix-2026-11-27.sql.gz | mysql nebrix
```

Test restores regularly in a non-production environment.

## Optional hardening: append-only triggers

The application has no code path that updates or deletes payment events, audit log entries or credit ledger rows. If your database user may create triggers, enforce this in the database as well:

```bash
php bin/nebrix db:triggers --install
```

`db:triggers` shows the state, `--remove` removes them (e.g. before restoring a backup). The command creates these statements (shown for two tables):

```sql
CREATE TRIGGER nx_payment_events_no_update BEFORE UPDATE ON nx_payment_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'nx_payment_events is append-only';
CREATE TRIGGER nx_payment_events_no_delete BEFORE DELETE ON nx_payment_events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'nx_payment_events is append-only';
CREATE TRIGGER nx_audit_log_no_update BEFORE UPDATE ON nx_audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'nx_audit_log is append-only';
CREATE TRIGGER nx_audit_log_no_delete BEFORE DELETE ON nx_audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'nx_audit_log is append-only';
```

Additionally the web application's database user can be restricted to `SELECT, INSERT, UPDATE, DELETE` while migrations run with a separate user that has DDL privileges.
