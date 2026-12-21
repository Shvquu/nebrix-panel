# Configuration

Configuration is split into two layers:

1. **Infrastructure settings** in `.env` – read at start-up, changed by the server operator.
2. **Business settings** in the database – changed in the admin panel (Admin → Settings, Payments, Mail templates, Integrations). Secret values are encrypted with `APP_KEY`.

## Environment variables (`.env`)

| Variable | Default | Description |
|---|---|---|
| `APP_NAME` | `Nebrix` | Fallback name (the company name in the admin settings takes precedence in the UI). |
| `APP_ENV` | `production` | `production`, `staging` or `local`. |
| `APP_DEBUG` | `false` | Shows exception details only when `APP_ENV=local` **and** `APP_DEBUG=true`. Never enable in production. |
| `APP_URL` | – | Public base URL, e.g. `https://panel.example.com`. Used for links in e-mails, payment return URLs, Origin checks and the secure cookie default. |
| `APP_KEY` | – | 32-byte key (`base64:…`) generated with `php bin/nebrix key:generate`. Required. Back it up. |
| `APP_PREVIOUS_KEYS` | – | Comma-separated old keys that may still decrypt data after a rotation. |
| `APP_HSTS` | `true` | Sends `Strict-Transport-Security` on HTTPS requests. |
| `TRUSTED_PROXIES` | – | Comma-separated IPs/CIDRs of reverse proxies. Only these may set `X-Forwarded-For/Proto/Host`. |
| `APP_PORT` | `8080` | Host port used by `docker-compose.yml`. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_SOCKET` | – | Database connection. `DB_SOCKET` takes precedence over host/port. |
| `SESSION_DRIVER` | `database` | Where sessions are stored: `database` (`nx_sessions`) or `redis` (needs `REDIS_URL`). |
| `RATE_LIMIT_DRIVER` | `database` | Where rate-limit counters are stored: `database` (`nx_rate_limits`) or `redis`. |
| `REDIS_URL` | – | `redis://[user:password@]host:6379/0`, `rediss://…` for TLS, or `unix:///path/to/redis.sock`. Only used by the Redis drivers. |
| `REDIS_PREFIX` | `nebrix:` | Key prefix – use a different one per installation when several share a Redis server. |
| `REDIS_TIMEOUT` | `2` | Connect and read timeout in seconds. |
| `SESSION_IDLE_MINUTES` | `60` | Sign-out after inactivity. |
| `SESSION_LIFETIME_HOURS` | `12` | Absolute session lifetime. |
| `SESSION_SECURE_COOKIE` | `true` if `APP_URL` is HTTPS | Marks the session cookie `Secure` (and uses the `__Host-` prefix). Leave it unset so it follows `APP_URL`; `true` on a plain-HTTP installation makes sign-in impossible (the browser drops the cookie). |
| `LOG_PATH` | `storage/logs/nebrix.log` | Log file, or `php://stderr` in containers. |
| `LOG_LEVEL` | `info` | `debug`, `info`, `notice`, `warning`, `error`. |
| `LOG_RETENTION_DAYS` | `30` | Rotated daily log files to keep. |
| `INTEGRATIONS_ALLOW_HTTP` | `false` | Allow plain-HTTP integration endpoints (lab setups only). |
| `INTEGRATIONS_ALLOW_LOOPBACK` | `false` | Allow integrations on `127.0.0.0/8`/`::1` (same host). |
| `INTEGRATIONS_TIMEOUT` | `20` | Timeout in seconds for integration API requests. |
| `CONSOLE_WS_URL` | `APP_URL` with `ws(s)://` + `/console/ws` | Public WebSocket URL of the console proxy. |
| `CONSOLE_LISTEN` | `127.0.0.1:8081` | Listen address of `console:proxy` (overridden by `--listen`; docker-compose uses `--listen=0.0.0.0:8081` inside the container and publishes it on 127.0.0.1 only). |
| `CONSOLE_MAX_CONNECTIONS` / `CONSOLE_MAX_LIFETIME` | `100` / `14400` | Concurrent console connections and maximum session length in seconds. |
| `CONSOLE_MAX_PER_IP` / `CONSOLE_MAX_PER_USER` | `10` / `3` | Concurrent connections per client IP (uses `X-Forwarded-For` from `TRUSTED_PROXIES`) and open consoles per panel user; `0` = unlimited. |
| `CONSOLE_MEMORY_LIMIT` | `512M` | PHP memory limit of the long-running console proxy. |
| `CONSOLE_PORT` | `8081` | Host port of the console service in docker-compose (bound to 127.0.0.1). |
| `LEGACY_DB_HOST`, `LEGACY_DB_PORT`, `LEGACY_DB_DATABASE`, `LEGACY_DB_USERNAME`, `LEGACY_DB_PASSWORD` | – | Optional, only for `legacy:import` when the RED-Host database is a separate database. |
| `INVOICE_ARCHIVE_PATH` | `storage/invoices` | Archive of issued invoice documents (PDF and XRechnung XML). Must be writable by web, worker and scheduler, persistent (docker-compose: volume `invoices`) and included in backups – see [DATABASE.md](DATABASE.md#invoice-archive). |

### Key rotation

1. Generate a new key: `php bin/nebrix key:generate`.
2. Set `APP_PREVIOUS_KEYS` to the current key and `APP_KEY` to the new one. Restart web, worker and scheduler.
3. Values are decrypted with any configured key; new and updated values are encrypted with the new key. Re-save secrets in the admin panel (SMTP password, payment keys, integration tokens) to re-encrypt them, then remove the old key once nothing depends on it. Customer 2FA secrets and service credentials keep working as long as the old key stays in `APP_PREVIOUS_KEYS`.

## Redis (optional)

For many concurrent users, sessions and rate limits can move from the database to Redis (`SESSION_DRIVER=redis`, `RATE_LIMIT_DRIVER=redis`, both independent). Behaviour stays the same: session IDs are stored only as SHA-256 hashes, sessions expire after the idle timeout and the absolute lifetime (Redis TTL), a revoked session is never written back (atomic Lua update), counters are incremented atomically. Requirements:

* Redis 6 or newer with a password (`requirepass` or ACL user), reachable only from the panel hosts (web, worker, scheduler); use `rediss://` across networks.
* `maxmemory-policy noeviction`: with an evicting policy Redis could drop sessions or rate-limit counters when memory is full (counters dropped = limits reset).
* Docker Compose: `docker compose --profile redis up -d` starts the bundled Redis (password from `REDIS_PASSWORD`, `noeviction`, no persistence); set `REDIS_URL=redis://:<REDIS_PASSWORD>@redis:6379/0`.

When Redis is unreachable, requests that need a session or a rate limit fail with an error page (nothing falls back silently to an unlimited state). Switching the session driver signs everybody out; switching the rate-limit driver starts all counters at zero. Admin → Settings → System shows the drivers in use and whether Redis answers.

## Admin settings (database)

Admin → Settings groups the following settings. All changes are audit-logged (keys only, never values).

### General
Company name, address, contact/support e-mail, phone, VAT ID, website, legal URLs (terms, privacy, imprint), default and available languages (English, German), default currency, time zone, date and time format.

### Legal texts (`/admin/legal`, permission `settings.general`)

Imprint, privacy policy and terms and conditions as own pages: `/impressum`, `/datenschutz`, `/agb` (settings `legal.imprint_text`, `legal.privacy_text`, `legal.terms_text`, Markdown, max. 100,000 characters, saves are audit-logged as `settings.legal_text_updated`). A page is online while its text is not empty, also with the website switched off, and shows "Last updated" (time of the last save). Its address then replaces the external legal URL of Settings → General everywhere the panel links to it (website footer, registration, cart and order, status page, auth pages); without a text the external URL is used. The pages are listed in the sitemap and allowed in robots.txt.

The payment information page `/zahlungsarten` (setting `legal.payment_text`, title "Payment methods") works the same way but has no external URL; it is linked in the website footer under "Legal". Payment providers such as Klarna ask for its address during onboarding. While no text is saved, its form offers a draft from the enabled payment methods (card and SEPA direct debit via Stripe, PayPal, account credit) plus the Klarna options invoice (30 days), three instalments and financing with the warning "Achtung! Kreditaufnahme kostet Geld."; remove the options that are not offered before saving. Klarna is offered through Stripe Checkout, which uses the payment methods enabled in the Stripe Dashboard.

The cancellation policy `/widerruf` (setting `legal.withdrawal_text`, title "Cancellation policy", German "Widerrufsbelehrung") works the same way and has no external URL either. Paste the policy with the model withdrawal form; it should name the online withdrawal function `/withdraw-contract`. It is linked in the website footer under "Legal", on the withdrawal form and next to the checkbox for the immediate start in the cart and on the order page.

Cart and order page ask for two checkboxes: the terms and the express request to start the service before the withdrawal period ends, with the note that the right of withdrawal is lost once the contract has been completely fulfilled (§ 356 (4), § 357a (2) BGB). Without that request a consumer who withdraws would owe nothing for the time used. Both are recorded in the audit log of the order (`order.placed`, `immediate_start_requested`). Orders through the API and MCP only need `accept_terms`.

For a new installation the imprint form offers a draft (§ 5 DDG) from the company details; texts that still contain its `[placeholders]` are refused. The panel does not write privacy policies or terms: paste texts from a generator or a lawyer.

Language: signed-in users see their profile language; visitors who are not signed in see their browser's preferred language (`Accept-Language`) if it is one of the available languages, otherwise the default language. New accounts keep the language they registered in, and receipts for declarations of guests are sent in the language of the form. Texts stored on invoices (line descriptions) are written in the customer's language.

### Authentication
| Setting | Default |
|---|---|
| Allow new customer registrations | on |
| Allow customer logins (staff can always sign in) | on |
| Require e-mail verification | on |
| Require acceptance of terms/privacy at registration | on |
| Require two-factor authentication for staff | off – **recommended: on** |
| Failed logins before lockout / lockout duration | 5 / 15 minutes |
| CAPTCHA on registration and password reset (hCaptcha or Cloudflare Turnstile, site key, secret key) | off |

With a CAPTCHA provider the widget script of the provider is loaded on the registration and password reset pages only (the Content Security Policy is extended for these pages). Tokens are verified server-side; if the provider cannot be reached the form is rejected.

### Billing
| Setting | Default |
|---|---|
| Invoice / order number prefix | `NX-` / `ORD-` |
| Invoice payment term | 7 days |
| Create renewal invoices … days before due date | 7 |
| Suspend unpaid services … days after due date | 1 |
| Terminate suspended services after … days | 0 (never automatically) |
| Supported currencies | EUR |
| Number prefix for cancellation and correction documents (`billing.credit_note_prefix`) | `RK-` – must not be empty or equal to the invoice prefix (both share one number column) |
| Pay renewal invoices automatically from account credit (`billing.auto_pay_credit`) | on – applies to customers whose profile option is on: new customers start with it on, customers who existed before the update with it off; never for cancelled or ended services. Needs the payment method "account credit" |
| Payment reminders, days relative to the due date (`billing.reminder_offsets`) | `-3,1` (3 days before and 1 day after); empty = no reminders |

The tax rate of a product is its domestic rate; which rate (or 0 %) an invoice really carries is decided by the tax settings below.

### Taxes (Settings → General)
| Setting | Default |
|---|---|
| Country of the business (`tax.home_country`) | `DE` |
| Small business, § 19 UStG (`tax.small_business`) + invoice note | off – invoices show 0 % VAT, category E and the note. **A sole proprietorship (Einzelunternehmen) is not automatically a small business**; switch this on only if your tax advisor confirms the § 19 UStG status. |
| Reverse charge for EU business customers (`tax.reverse_charge`) + invoice note | on – applies only to customers in another EU country whose VAT ID was confirmed by VIES; otherwise VAT is charged. |
| OSS (`tax.oss`) | off – when on, EU private customers pay the standard rate of their country (built-in table). Switch on once your EU-wide B2C distance sales exceed 10,000 EUR per year or you opted in to OSS. |
| Standard rate overrides (`tax.rate_overrides`) | empty – one line per country, e.g. `EE=2400` (basis points). The built-in rates were current in November 2026; correct any later change here. |
| No VAT outside the EU (`tax.non_eu_exempt`) + invoice note | off – when on, customers in third countries are invoiced without VAT (category O). Check registration duties in the customer's country. |

VAT IDs are checked against the EU VIES service when a customer saves the profile (or staff edits it) and re-checked by the scheduler (`tax.recheck_vat_ids`, hourly in small batches with a pause between requests; each VAT ID every 30 days). Reverse charge additionally needs a company name that matches the holder name VIES reports (where the member state discloses it). While VIES is unavailable, an earlier result for the same VAT ID is kept. Renewal invoices use the customer's current status. All tax decisions are a technical implementation – have them confirmed by a tax advisor before going live.

### Invoice details (Settings → General)
| Setting | Purpose |
|---|---|
| Seller street, postcode, city | Address on invoices (company name, e-mail, phone and VAT ID come from General). |
| VAT ID / tax number (`invoice.seller_vat_id`, `invoice.seller_tax_number`) | At least one is required on invoices (§ 14 UStG); small businesses without VAT ID use the tax number. |
| Contact person (`invoice.contact_name`) | Required for XRechnung (BR-DE-5) together with the contact e-mail and phone. |
| Account holder, IBAN, BIC | Bank transfer details on PDF and XRechnung (payment means 58). |
| Invoice footer | Commercial register, managing directors, court. |
| Attach e-invoices for business customers (`invoice.e_invoice_b2b`) | on – customers with a company or VAT ID also receive the XRechnung XML. |

Since 1 January 2025 German businesses must be able to receive e-invoices; issuing them for domestic B2B becomes mandatory step by step until 2028. The XML follows XRechnung 3.0 (UN/CEFACT CII).

### Branding
Logo and favicon upload (PNG, JPEG, WebP, ICO; max 1 MB), primary/secondary/accent colours, default theme (system/light/dark), login headline and subtitle, dashboard notice, e-mail header colour and footer. Colours are delivered as `/branding.css` so the strict Content Security Policy stays intact.

### Public website (Settings → Branding & design)
Website on/off (on: `/` shows the website), headline (`*word*` highlights) and text of the start page (empty = translated default texts), text of the "About us" page (empty = no page), advantages per product page (`Title | Text` per line), feature highlights and partner/API section on/off, Trustpilot domain and the optional TrustBox business unit and template IDs (24 hexadecimal characters each). See [ADMIN_GUIDE.md](ADMIN_GUIDE.md#public-website).

### Marketing (Settings → Marketing)
Permission `settings.branding`; `config/settings/marketing.php`. Details: [MARKETING.md](MARKETING.md).

| Setting | Default |
|---|---|
| Preview image for social networks (`seo.og_image`, set by the upload: PNG/JPEG, max. 2 MB) | – (no `og:image`) |
| Meta description of the start page (`seo.home_description`) | empty = default text |
| Profiles of your company (`seo.same_as`, one `https://` address per line, JSON-LD `sameAs`) | – |
| Show the blog on the website (`blog.enabled`) | off |
| Posts per page (`blog.per_page`) / latest posts on the start page (`blog.home_posts`, 0 = none) | 10 / 3 |
| Offer the newsletter (`newsletter.enabled`) | off |
| Confirmation link valid for … hours (`newsletter.confirm_hours`) | 48 |
| Confirmation e-mails per recipient domain and hour (`newsletter.confirm_mails_per_domain`) | 20 |
| Confirmation e-mails per hour in total (`newsletter.confirm_mails_per_hour`) | 100 |
| E-mails per batch (`newsletter.batch_size`) / seconds between two batches (`newsletter.batch_interval`) | 50 / 60 |
| Invite customers to write a review (`reviews.enabled`) | off – only customers who consented |
| Send the invitation … days after the first service became active (`reviews.delay_days`) | 14 |
| Review link (`reviews.review_url`, Trustpilot `https://` address) | – (without a link nothing is sent) |

### Mail (SMTP)
Enable SMTP, host, port, encryption (STARTTLS / SMTPS / none), TLS certificate verification (on; can only be switched off for a mail server on this machine – `localhost`/`127.0.0.1` – with a self-signed certificate), username, password (encrypted), sender address and name. *Test connection* shows the SMTP server's answer when the connection or login fails (the client side of the dialogue, which contains the encoded credentials, is never shown). While SMTP is disabled, e-mails are written to the application log. Use "Send test e-mail" after saving. E-mails are sent by the queue worker, so the worker must run.

E-mail texts are edited in Admin → Mail templates (subject, HTML and plain-text body with `{{ variable }}` placeholders; preview and reset to default available). Every template exists in English and German; customers receive the version in their account language (guests: the default language), other languages fall back to English.

### Payments
Configured in Admin → Payments: PayPal (mode sandbox/live, client ID, client secret, webhook ID), Stripe (mode test/live, publishable key, secret key, webhook signing secret) and account credit. See [PAYMENTS.md](PAYMENTS.md).

### System
| Setting | Default |
|---|---|
| Maintenance mode / message | off – customers see the message; staff with admin access can still sign in |
| Verbose (debug) logging | off |
| Integration log retention | 30 days |
| Login history retention | 180 days |
| Enable support tickets | on |

### REST API
| Setting | Default |
|---|---|
| Enable the REST API (`api.enabled`) | **off** – `/api/v1` answers `404 api_disabled` |
| Customers may create API tokens (`api.customer_tokens`) | on – when off (or while customer logins are disabled), only staff tokens work |
| Requests per minute and user (`api.rate_limit`) | 120 (10–6000), shared by all tokens of an account |

See [API.md](API.md#rest-api-v1) for tokens, scopes and endpoints.

### Discord (Settings → System)
| Setting | Default |
|---|---|
| Customers can link their Discord account (`discord.enabled`) | off |
| Application (client) ID / client secret (encrypted) | – |
| Bot token (encrypted), server (guild) ID | – (needed for server join and roles) |
| Add customers to the server when they link (`discord.join_guild`) | on |
| Role for linked customers / role for customers with an active service (role IDs) | – |
| Invite link (`https://discord.gg/…`) | – (shown on the dashboard) |

The redirect URI to register at Discord is shown on the settings page. Set-up: [INTEGRATIONS.md](INTEGRATIONS.md#discord-account-link-and-roles).

### Server self-service (Settings → System)
`config/settings/server.php`. Details: [SERVER_FEATURES.md](SERVER_FEATURES.md).

| Setting | Default |
|---|---|
| SSH keys per customer (`server.ssh_keys_max`, 1–50) | 10 |
| DNS record changes per domain and hour (`server.dns_changes_per_hour`) | 60 |
| Reverse DNS changes per service and hour (`server.rdns_changes_per_hour`) | 20 |
| Snapshot requests per server and hour (`server.snapshot_requests_per_hour`) | 10 |
| Cache resource graphs for … seconds (`server.graph_cache_seconds`, 10–900) | 60 |

Elsewhere: *Customers manage the DNS records of their domains* (`dns_management`) on SKRIME and INWX integrations (off), *Snapshots per server* (`max_snapshots`, 0–50) on VPS/LXC products, *Reverse DNS through Hetzner Robot* on IP pools.

### Support & help center (Settings → System)
`config/settings/support.php`. Details: [SUPPORT.md](SUPPORT.md).

| Setting | Default |
|---|---|
| Enable the public help center (`support.help_center_enabled`) | on |
| Suggest help articles while customers write a ticket subject (`support.ticket_suggestions`) | on |
| Allow attachments in tickets (`support.attachments_enabled`) | on – stored under `storage/attachments` |
| Maximum size per attachment (`support.attachment_max_mb`, 1–25 MB) / attachments per message (`support.attachment_max_files`, 1–10) | 5 / 3 |
| Attachment upload quota per customer and day (`support.attachment_daily_mb`) | 50 MB |
| Ask customers to rate closed tickets (`support.ratings_enabled`) | on |
| Accept e-mail replies to ticket notifications (`support.email_replies_enabled`) | off |
| Local part / domain of the reply address (`support.reply_local_part`, `support.reply_domain`) | `support` / – |
| Validity of personal reply addresses (`support.reply_address_days`) | 90 days |
| Shared secret for the inbound e-mail webhook (`support.inbound_secret`, encrypted, ≥ 32 characters) | – |

PHP's `upload_max_filesize` and `post_max_size` must allow the attachment limits. E-mail replies: [INTEGRATIONS.md](INTEGRATIONS.md#inbound-e-mail-ticket-replies).

### AI assistant (Settings → System)
| Setting | Default |
|---|---|
| Enable the AI assistant in the help center (`assistant.enabled`) | **off** |
| Anthropic API key (`assistant.api_key`, encrypted) | – |
| Model ID (`assistant.model`, `claude-…`) | the currently recommended model |
| Effort (`assistant.effort`: low, medium, high) | low |
| Maximum tokens per answer (`assistant.max_tokens`) / maximum question length (`assistant.max_question_chars`) | 2000 / 500 |
| Questions per customer and hour / day (`assistant.hourly_limit`, `assistant.daily_limit`) | 10 / 30 |
| Questions per day in total, cost cap (`assistant.global_daily_limit`) | 500 |

Set-up and data sent: [INTEGRATIONS.md](INTEGRATIONS.md#claude-api-ai-assistant).

### Notifications (Settings → System)
| Setting | Default |
|---|---|
| Offer Discord direct messages to customers with a linked Discord account (`notifications.discord_dm`) | off – needs the Discord bot token |
| Discord channel webhook for staff notifications (`notifications.staff_webhook_url`, encrypted, `https://discord.com/api/webhooks/<id>/<token>`) | – |
| Events posted to the staff channel (`notifications.staff_events`) | new order, new ticket, failed payment, failed provisioning |
| Visitors can subscribe to status page updates by e-mail (`notifications.status_subscriptions`) | on |

Customers choose the optional e-mails (and Discord messages) under Account → Notifications; invoices, security, account and contract e-mails are always sent.

### Refer a friend (Settings → General)
| Setting | Default |
|---|---|
| Enable "Refer a friend" (`referral.enabled`) | off |
| Reward for the referrer (`referral.reward`, credit in the default currency) | 5.00 |
| Welcome credit for the referred customer (`referral.welcome`, 0 = none) | 0 |
| Minimum net amount of the qualifying invoice (`referral.min_amount`) | 10.00 |
| Holding period after payment (`referral.holding_days`) | 14 days |
| Maximum rewards per referrer and month (`referral.monthly_limit`) | 10 |

Amounts are entered as decimals (`5`, `2.50` or `2,50`) and booked in the default currency. Keep reward and welcome credit together **below** the minimum amount – otherwise a second account of the same person pays off. How referrals qualify: [ADMIN_GUIDE.md](ADMIN_GUIDE.md#refer-a-friend).

Coupon codes have no global settings; they are managed under Sales → Coupons ([ADMIN_GUIDE.md](ADMIN_GUIDE.md#coupons)).

### Orders, cart & add-ons (Settings → General)
| Setting | Default |
|---|---|
| Maximum items in a cart (`orders.cart_max_items`, 1–50) | 20 |
| Cap of first-period-only discounts in months of the monthly price (`orders.first_period_discount_cap_months`, 0 = no cap) | 0 |
| Delete carts not changed for … days (`orders.cart_retention_days`) | 30 |

Billing cycles are set per product (*Additional billing cycles*), bundles and add-ons under Sales – see [ORDERS.md](ORDERS.md).

### Finance (Settings → Finance)
Permission `finance.settings`; `config/settings/finance.php`. All features are off by default. Details and account defaults: [FINANCE.md](FINANCE.md).

| Group | Settings |
|---|---|
| Accounting export (DATEV) | consultant and client number, chart of accounts (SKR 03 default / SKR 04), account length (4), first month of the fiscal year, *Festschreibung* (off), customer accounts (per customer from base `10000`, or one collective account), revenue accounts per tax case, account for prepaid customer credit, BU keys, export of payment bookings (off) with bank/PayPal/Stripe accounts (empty = defaults) |
| lexoffice | transfer on/off, API key (encrypted), automatic hourly transfer (off), start date, posting categories per tax case – see [INTEGRATIONS.md](INTEGRATIONS.md#lexoffice-accounting) |
| Bank statement import | book clear matches automatically (on), maximum statement file size (5120 KB) |
| Gift cards | redeem (off), buy (off), minimum/maximum value (10.00 / 500.00), validity of bought cards (36 months), note on gift card invoices |
| Partner program | on/off (needs *Refer a friend*), commission (10 % of the paid net amount), for invoices within … months after sign-up (12), holding period (30 days), minimum payout (50.00), partner terms URL and version, partners receive no credit reward (on) |
| Reseller tiers | automatic group assignment (off), at most one downgrade per … days (90) |

## Scheduler tasks

`php bin/nebrix schedule:run` (every minute) runs these tasks when due:

| Task | Interval | Action |
|---|---|---|
| `queue.release_stale` | 5 min | Returns jobs whose worker died to the queue. |
| `billing.renewal_invoices` | 15 min | Creates renewal invoices for services due within the configured notice period. |
| `billing.auto_pay_credit` | 15 min | Pays renewal invoices due within one day from account credit (customers with the option on; not for cancelled or ended services). |
| `billing.payment_reminders` | 60 min | Sends payment reminders according to `billing.reminder_offsets` (each offset at most once per invoice; not for cancelled or ended services). |
| `billing.suspend_overdue` | 15 min | Suspends active services whose renewal invoice is unpaid after the grace period. |
| `billing.terminate_suspended` | 60 min | Terminates long-suspended services – only if "terminate after" is > 0. |
| `services.cancellations` | 60 min | Terminates services whose cancellation date has been reached and whose declaration is still scheduled. |
| `billing.cancel_stale_orders` | 60 min | Cancels unpaid orders/invoices of new orders after 14 days and releases stock. |
| `status.maintenance` | 5 min | Starts announced maintenance at its start time and completes it at its planned end (status page). |
| `services.package_changes` | 15 min | Starts downgrades whose date has come (queue job `service.change`) and cancels upgrade invoices that stayed unpaid for 14 days. |
| `referrals.process` | 60 min | Qualifies referrals whose referred customer has paid with real money, credits rewards after the holding period, resets referrals whose payment was refunded, removes sign-up IP addresses after the login-history retention. Does nothing (except the IP clean-up) while the feature is off. |
| `hetzner.wipe` | 5 min | Advances the automatic disk wipes of returned Hetzner servers by one step each (rescue system, SSH start, progress, return to the pool); up to 20 per run. Does nothing for integrations without *automatic wiping*. |
| `domains.renew` | 60 min | SKRIME domains: renews (`product/renew`) every active domain whose expiry at SKRIME lies before the paid-until date; at most once per expiry date. |
| `discord.sync_roles` | 30 min | Queues a role sync for Discord links whose roles changed (or were not checked for a day). |
| `tax.recheck_vat_ids` | 60 min | Re-checks up to 20 VAT IDs that are older than 30 days or were never checked successfully. |
| `notifications.staff_discord` | 1 min | Queues one post to the staff Discord channel per new order, ticket, failed payment or failed provisioning (only with a webhook URL). |
| `status.subscriptions_cleanup` | 60 min | Deletes expired, unconfirmed status page subscriptions. |
| `reviews.invitations` | 60 min | Sends due review invitations (at most 200 per run; only while enabled and only to customers who consented). |
| `newsletter.prune_unconfirmed` | daily | Deletes unconfirmed newsletter sign-ups 7 days after their confirmation link expired. |
| `addons.process` | 15 min | Ends add-ons whose cancellation date has come, whose service ended or whose booking was refunded (removal by provisioner or staff); cancels add-on booking invoices unpaid for 14 days. |
| `carts.prune` | daily | Deletes carts unchanged for `orders.cart_retention_days`. |
| `accounting.lexoffice_sync` | 60 min | Transfers pending documents to lexoffice (only with *Transfer automatically*). |
| `partner.commissions` | 60 min | Reverses commissions of refunded/cancelled/charged-back invoices, accrues new ones and releases them after the holding period. |
| `tiers.evaluate` | daily | Evaluates the reseller tier rules (only when enabled). |
| `integrations.health` | 30 min | Runs the connection test of every enabled integration. |
| `maintenance.cleanup` | daily | Deletes expired sessions, tokens, rate-limit entries, cache entries, old login history and integration logs according to the retention settings. |

Concurrent scheduler runs are prevented with a database lock.
