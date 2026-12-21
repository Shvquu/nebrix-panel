# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [Semantic Versioning](https://semver.org/).

## [2.0.0-dev] – unreleased

Complete modernization of the RED-Host panel as **Nebrix**. The legacy PHP 7 application (only present in the git history) was audited and replaced; see [AUDIT.md](AUDIT.md) for findings and [UPGRADE_GUIDE.md](UPGRADE_GUIDE.md) for the migration.

### Added
- PHP 8.3/8.4 code base with Composer, PSR-4 autoloading, strict types, dependency injection container, HTTP kernel, router and middleware pipeline.
- MariaDB/MySQL schema with forward-only migrations (`nx_` tables next to legacy tables) and CLI (`bin/nebrix`).
- Authentication: Argon2id, password policy, e-mail verification, password reset, TOTP two-factor authentication with recovery codes, login history, account lockout and rate limiting, database sessions with hashed IDs.
- Role-based access control with Super Administrator, Administrator, Support, Finance, Customer and custom staff roles; audit log.
- Admin panel: dashboard, general/authentication/billing/branding/e-mail/system settings, logo and favicon upload, customers and customer groups, products for VPS/KVM, LXC, dedicated servers, webhosting, domains, Minecraft/game servers, TeamSpeak 3 and Nextcloud, orders, invoices, transactions and refunds, services, support tickets, integrations, e-mail templates, staff, roles, login history, background jobs.
- Customer panel: dashboard, store and ordering, services with live status and power actions, access data, orders, invoices and payments, credit top-up, support tickets, profile, security settings (password, 2FA, sessions), English and German.
- Integrations with encrypted credentials, SSRF protection and health checks: Proxmox VE (API tokens, KVM clone with cloud-init, LXC, multi-cluster), Pterodactyl, Nextcloud, TeamSpeak 3 ServerQuery.
- Payments: Stripe Checkout (official SDK) and PayPal Orders v2 with verified webhooks, account credit, manual payments, refunds and dispute handling, immutable payment event log, idempotent processing.
- Database job queue with retries/back-off and a scheduler for renewals, overdue suspension, optional termination, stale order cancellation, health checks and data retention.
- `legacy:import` for RED-Host customer accounts and balances.
- Docker image (PHP 8.4 + Apache, non-root), docker-compose with worker and scheduler, GitHub Actions CI (PHP 8.3/8.4, PHPStan, PHPUnit, composer audit).
- Test suite (unit, integration, feature) with mocked integrations and payment providers.
- Documentation set in `DOCUMENTATION/`.

### Added (infrastructure features)
- **Cancellation policy** `/widerruf`: a fifth legal text under Configuration → Legal texts, linked in the footer, on the withdrawal form and in the cart. Cart and order page now also ask for the express request to start the service before the withdrawal period ends (recorded in the audit log of the order).
- **Payment information page** `/zahlungsarten`: a fourth legal text under Configuration → Legal texts, linked in the website footer, with a draft from the enabled payment methods and the Klarna options (invoice, three instalments, financing) for the Klarna onboarding.
- **E-mail hosting with mailcow**: product category "E-mail hosting", mailcow integration (domains with package limits, DKIM, domain administrator with single sign-on, suspension, termination, package changes), mailbox and alias management for customers with the DNS records to set, four fixed packages (Mail S–XL, hidden until an integration is assigned) and the website page `/products/email`.
- Dedicated servers through the **Hetzner Robot** API: assignment from a server pool or ordering (opt-in, test mode by default), installation, firewall-based suspension, rescue system, resets, reverse DNS, reinstall, wipe queue on termination, optional cancellation.
- **Proxmox**: IP pools with static IPv4 addressing (admin UI), reinstall with selectable templates, root password reset (guest agent / cloud-init), graphical **noVNC console** through the new `console:proxy` WebSocket relay.
- **Plesk** webhosting (customers, subscriptions, suspension, single sign-on, password reset) and **INWX** domain registrations and transfers (prechecks before payment, registrant contacts, name servers, auth codes, renewal modes) behind a registrar interface.
- Service actions with input fields and confirmation, staff remote actions, reinstall flow through the provisioning queue.
- `legacy:import --only=services,tickets,history` for RED-Host services (Proxmox, TeamSpeak, Pterodactyl, Plesk), tickets and payment history.
- Optional CAPTCHA (hCaptcha, Cloudflare Turnstile) on registration and password reset; `db:triggers` for append-only tables.

### Added (REST API)
- Token-authenticated REST API under `/api/v1` with an OpenAPI 3.1 document (`/api/v1/openapi.json`): account, products, order placement, services (status, actions, access data), invoices and payment start, support tickets; admin endpoints for customers, products, orders, invoices, service lifecycle and ticket replies.
- Personal access tokens (Account → API tokens): scopes, expiry, IP allowlist, shown once, stored hashed; admin overview and revocation (permission `api_tokens.manage`); settings to enable the API, allow customer tokens and set the rate limit.
- Stateless request handling for API routes (no session/CSRF, JSON errors), per-user rate limits, `Idempotency-Key` support for `POST` requests.
- Security review of the API; all findings fixed: single sign-on needs `services:credentials` and is never stored for replays, tokens are revoked on password change/reset, "sign out everywhere" and 2FA reset and their creation is e-mailed, scope checks before idempotent replays, write scopes require the view permission, suspension e-mails by default, internal suspension notes hidden from customers, customer tokens blocked while customer logins are disabled, rate limit per user plus a limit for live data, robust idempotency hashing and abandoned keys, anonymised token rows on account closure, super administrators' tokens protected. List-valued input for single-value fields is now a validation error instead of a server error (web and API).

### Added (billing, contracts and backups)
- **Automatic renewal from credit**: renewal invoices are paid from account credit on the due date (setting + per-customer opt-out); configurable **payment reminders** before/after the due date.
- **E-mails in the recipient's language**: every template in English and German, editor with language switch; customers receive their account language.
- **Cancellation button (§ 312k BGB) and withdrawal function** (EU Directive 2023/2673, since 19 June 2026): public forms linked on every page, immediate receipt e-mail, automatic end of the service at the end of the paid term for signed-in customers, review queue for guests/extraordinary cancellations/withdrawals (Admin → Cancellations), take-back by the customer, API endpoints.
- **EU VAT**: tax decision per invoice (standard, reverse charge with VIES-verified VAT ID, OSS rates per country, small business switch for § 19 UStG, optional exemption outside the EU), VAT ID check on profile changes and daily re-check, invoice tax notes.
- **Invoice documents**: PDF invoices (dompdf), XRechnung 3.0 (UN/CEFACT CII) for business customers, attachments in order/renewal e-mails, unchangeable archive with SHA-256 checks, cancellation and correction documents for cancelled invoices and refunds (prefix `RK-`), downloads for customers, staff and the API.
- **Customer backups**: Proxmox (vzdump to a backup storage, restore through the provisioning queue, deletion, cleanup on termination) and Pterodactyl (create, restore, download, delete) with per-product limits and strict ownership checks.

### Added (Plesk)
- SMTP: option to skip certificate verification for a mail server on the same machine (Plesk without a domain certificate; refused for remote hosts), and the SMTP connection test and test e-mail show the server's answer instead of a generic error.
- `.env.example` no longer forces `SESSION_SECURE_COOKIE=true`; it follows `APP_URL`, so installations on a plain-HTTP IP address can sign in.
- Installation guide: running on an IP address without a domain, Plesk mail server settings.
- Installation guide for Plesk (INSTALLATION.md, option C): document root, PHP handler, Composer, scheduled tasks for scheduler and worker, e-mail, console proxy, updates and backups.
- `public/uploads/.htaccess` blocks scripts, HTML and SVG in the upload folder on Apache hosts without the Docker configuration.

### Added (customer portal and Discord)
- Redesigned customer portal in the Nebrix colours (purple, blue, cyan; dark and light mode): grouped sidebar with icons and order menu by product group, product search in the top bar, profile card with customer number and credit, services in tabs by product group with order buttons, key figures (support PIN, products, monthly costs incl. VAT), Discord card; store filter by group and category.
- **Discord account link** (OAuth2) with optional server join and automatic roles for linked customers and customers with an active service (queue job, periodic re-sync, only panel-granted roles are removed); unlink by customer or staff; admin settings and status on the customer page.
- **Support PIN** for identity checks by phone or chat (encrypted, verified by staff without seeing it, renewable).
- Account closure now also removes the VIES holder name (previously kept).

### Security (review of the whole code base)
- Fixes from an independent four-part review (see SECURITY.md): renewal withdraws an unpaid upgrade, serialized orders for coupon limits, coupons only follow package changes to valid products, negative credit after chargebacks suspends services and blocks orders, disputed/refunded referral payments, login lockout per account and IPv6 network, role managers limited to their own permissions, public cancellation forms without mail bombing, Proxmox/TeamSpeak ownership checks before every action, upgrade chargebacks, tax country locked after the first paid invoice, due dates need `invoices.manage`, hidden status components, login timing, daily 2FA limit, no internal error texts for clients, suspension revokes API tokens, webhook rate limits and PayPal prechecks, credentials re-entry on endpoint change, strict loopback check for relaxed TLS, Proxmox backup storage kept on package changes, Plesk FTP prefix `nxw`, Docker port bound to `127.0.0.1`.

### Changed (admin design)
- The admin area uses the design of the customer portal: sidebar with icons and grouped sections (only those the role may use), customer search in the top bar, shortcuts to the status page and the customer area, avatar with role, dashboard with hero, quick actions and key figure cards; dark/light mode and phone layout.

### Added (status page)
- Public **status page** `/status` and `/status.json`: components with automatic state (incidents, maintenance, failed integration health checks), incidents with impact and timeline, **maintenance announcements** with automatic start/end, history of 14 days; notice on the customer dashboard; optional e-mail notification of affected customers (EN/DE); admin management with drafts, permission `status.manage`, scheduler task `status.maintenance`, migration `2026_11_29_000016`.

### Security (sixth review)
- Fixes from four independent reviews of the latest features (see SECURITY.md): SKRIME ownership by product ID (domain takeover via failed orders), no repeat orders or renewals after lost answers, renewals only for paid periods; Hetzner rescue boot confirmation, host key fingerprints, checked wipe steps, auction price validation, queue fixes, termination of undelivered purchases; Proxmox container time and output limits, SSH environment not passed on, IPv6 socket addresses, overlapping and special IPv6 pools refused; alert mail budgets, password reset lifts the lockout, auxiliary storage errors never abort payments, more location evidence conflicts and a filter for missing evidence.

### Added (Pterodactyl 2.x, game server configurator)
- **Pterodactyl 2.x**: eggs are read through `/api/application/eggs/{id}` (the nest endpoints were removed in 2.0); the panel version is detected automatically or set per integration; the nest ID is only needed for 1.x; egg images as single value or map. Tested against a fake, not against a real 2.0 beta panel.
- **Game server configurator**: memory, CPU cores, disk, backups, databases and additional ports with maxima and step prices; later changes through the upgrade/downgrade flow and the Pterodactyl build endpoint.

### Added (marketing: SEO, landing pages, blog, review invitations, newsletter)
- **SEO**: generated `/robots.txt` (private areas disallowed, sitemap linked) and `/sitemap.xml` (public content only, `lastmod`, only while the website is on); canonical address, meta description, OpenGraph and Twitter card tags on every website page, preview image for social networks (Settings → Marketing); schema.org JSON-LD (Organization/WebSite, BreadcrumbList, Product + Offer with the shown gross price, FAQPage, BlogPosting) as data blocks – CSP unchanged. The static `public/robots.txt` was removed.
- **Landing pages** at `/{slug}` (fallback route, reserved addresses refused): draft/published, staff preview, SEO fields, hero, Markdown introduction, advantages, FAQ and the packages/configurators of a product page.
- **Blog**: Markdown posts with cover image, author and (scheduled) publication date, `/blog` with pagination, Atom feed `/blog/feed.xml`, latest posts on the start page.
- **Review invitations** (off by default): one Trustpilot invitation per customer N days after the first service became active, only with explicit consent (unticked checkbox at registration and order, toggle in Account → E-mail preferences), opt-out link and one-click headers; scheduler task `reviews.invitations`.
- **Newsletter** (off by default): sign-up with double opt-in (CSRF, CAPTCHA, rate limits, same answer for every address), one-click unsubscribe (RFC 8058), subscription in the customer account, subscriber list with CSV export, campaigns in throttled batches through the job queue with per-recipient idempotency (no open/click tracking).
- Permissions `content.view`, `content.manage`, `newsletter.view`, `newsletter.manage`, `newsletter.export` (group *Marketing*); migrations `2026_11_30_000030_create_marketing_content`, `2026_11_30_000031_create_review_invitations`, `2026_11_30_000032_create_newsletter`. Details: [MARKETING.md](MARKETING.md).

### Added (support: help center, ticket improvements, notifications)
- **Help center** `/help`: categories and articles in safe Markdown, search, "Was this helpful?", article suggestions while customers write a ticket subject; managed under Support → Help center (permission `help_center.manage`).
- **AI assistant** (off by default): `/help/assistant` answers signed-in customers from the published help articles through the Claude API; answers marked as AI-generated with "Create ticket"; strict question, token, per-customer and daily limits; no customer data is sent. Tested against a mock only.
- **Tickets**: attachments for customers and staff (images, PDF, text; checked by content, stored under `storage/attachments`), canned responses with placeholders (permission `canned_responses.manage`), assignment e-mail, satisfaction rating of closed tickets, **e-mail replies** through a signed personal Reply-To address and the HMAC-signed webhook `/webhooks/inbound-mail` (sender check, quote stripping, auto-reply filter, idempotent by Message-ID).
- **Notifications**: Account → Notifications lets customers switch off optional e-mails (invoices, security and contract e-mails are always sent), optional **Discord direct messages**, staff posts to a **Discord channel webhook** (new orders, tickets, failed payments and provisioning – numbers and links only), **status page subscriptions** with double opt-in and one-click unsubscribe; scheduler tasks `notifications.staff_discord`, `status.subscriptions_cleanup`.
- Migrations `2026_11_30_000040_create_help_center`, `2026_11_30_000041_extend_support_tickets`, `2026_11_30_000042_create_notification_tables`; Docker volume `attachments`. Details: [SUPPORT.md](SUPPORT.md).

### Added (server self-service: DNS, SSH keys, templates, snapshots, graphs, reverse DNS)
- **DNS records** (A, AAAA, CNAME, MX, TXT, SRV, CAA) for SKRIME and INWX domains whose zone is hosted there, switched on per registrar integration; strict validation, applied directly, audit-logged and rate-limited per domain.
- **SSH keys** in the account (Ed25519, ECDSA, RSA ≥ 2048 bit; parsed, SHA256 fingerprint), chosen when ordering or reinstalling a Proxmox server (cloud-init `sshkeys` / LXC `ssh-public-keys`); only the owner's keys are used.
- **Server templates** (Infrastructure → Server templates): OS/app templates per Proxmox integration assigned to products, offered at order and reinstall next to the previous template settings.
- **Snapshots** for Proxmox KVM/LXC (create, roll back, delete) through the queue with a per-product limit; **resource graphs** (CPU, memory, network, disk I/O) from Proxmox `rrddata`, drawn CSP-safe.
- **Reverse DNS self-service** through Hetzner Robot for dedicated servers and for Proxmox addresses of IP pools linked to a Robot integration; **additional IPv4 addresses** for Proxmox servers (add-on provisioner `ipv4`, staff add/remove by hand).
- Proxmox tokens need `VM.Snapshot`/`VM.Snapshot.Rollback` for snapshots (graphs: `VM.Audit`). Tested against fakes of Proxmox, Robot, SKRIME and INWX only. Migrations `2026_11_30_000050_create_ssh_keys`, `2026_11_30_000051_create_server_templates`, `2026_11_30_000052_create_server_snapshot_tasks`, `2026_11_30_000053_add_ip_pool_rdns_and_addon_addresses`. Details: [SERVER_FEATURES.md](SERVER_FEATURES.md).

### Added (orders: billing cycles, cart, bundles, add-ons)
- **Several billing cycles per product** (quarterly, every 6 months, annually with a discount in %): chosen on the website and the order page, used by orders, services, renewals, cancellations, package changes and new resources; previous lowest price (§ 11 PAngV) per cycle; customers can switch the cycle for the next term. REST API: `billing_cycle` on `POST /api/v1/orders`, `billing_cycles` on products.
- **Cart** (`/cart`): several products with cycle, options, configuration and add-ons, one coupon, one order and one invoice; prices recalculated at checkout and compared with the confirmed total; guests' website selections carried through sign-in.
- **Bundles** (Sales → Bundles): 2–5 products/categories cheaper together, best complete bundle applied automatically, never stacked with promotions or sales.
- **Add-ons** (Sales → Add-ons): IPv4, backup storage, priority support or custom extras booked with the order or later (prorated invoice of type `addon`), renewed as separate lines, cancelled for the end of the term; staff queue *Add-ons to set up*; scheduler tasks `addons.process`, `carts.prune`.
- Migrations `2026_11_30_000021_add_billing_cycles`, `2026_11_30_000022_create_carts`, `2026_11_30_000023_create_bundles`, `2026_11_30_000024_create_addons`. Details: [ORDERS.md](ORDERS.md).

### Added (finance: accounting export, bank import, gift cards, partners, reseller tiers)
- **Accounting export**: DATEV posting batch (EXTF 700, format version 13) and CSV exports of documents and payments; **lexoffice** transfer of invoices and correction documents (status, errors, "Sync now", optional hourly transfer) – tested against a mock only.
- **Bank statement import** (CAMT.053, bank CSV with presets and saved profiles): clear matches are booked like manual payments (gateway `bank`), everything else goes to a review list; duplicate protection per file and entry.
- **Gift cards**: codes created by staff (shown once, stored hashed) or bought by customers (invoice type `gift_card` without VAT as multi-purpose voucher, code e-mailed after the confirmed payment), redeemed as account credit with brute-force limits.
- **Partner program**: cash commissions for referred customers' paid invoices with holding period, reversal on refunds, encrypted payout details, payout approval and SEPA credit transfer file (pain.001.001.09), yearly statement.
- **Reseller tiers**: rules that move customers into customer groups by 12-month revenue or active services (daily evaluation).
- Permissions `accounting.export`, `bank.import`, `gift_cards.manage`, `partners.manage`, `finance.settings` (group *Finance*); scheduler tasks `accounting.lexoffice_sync`, `partner.commissions`, `tiers.evaluate`; migrations `2026_11_30_000060_create_accounting_sync`, `2026_11_30_000061_create_bank_import_tables`, `2026_11_30_000062_create_gift_cards`, `2026_11_30_000063_create_partner_program`, `2026_11_30_000064_create_customer_tiers`. Details: [FINANCE.md](FINANCE.md).

### Added (Discord bot)
- **Discord bot** on the panel's Discord application ([DISCORD.md](DISCORD.md)): signed interactions endpoint `/discord/interactions` (Ed25519, 5-minute window, replay protection, rate-limited failures), guild slash commands `/help`, `/link`, `/account`, `/services`, `/invoices` (German names and answers for German clients, answers only visible to the asking member), command registration in Admin → Discord and with `bin/nebrix discord:commands`.
- Gateway worker `bin/nebrix discord:gateway` (new `discord` service in docker-compose): heartbeats, resume, reconnect with backoff, waits after a refused token or intents until the settings change, bot status line.
- Queued channel messages (`nx_discord_messages`): edited in place when the content changes, posted again when deleted by hand, retried after rate limits, refused deliveries listed in Admin → Discord; mentions only when listed, never `@everyone`.
- Admin → Discord (permission `discord.manage`): set-up checks, endpoint URL, invite link, gateway state, registered commands, posted messages; Discord settings moved to their own settings page.
- **Support tickets in Discord** ([DISCORD.md](DISCORD.md#tickets)): ticket panel with an "Open a ticket" button (Admin → Discord → Tickets in Discord), form, panel ticket plus a private thread per ticket (queue job `discord.ticket`), Reply and Close buttons for the ticket owner and linked staff (`tickets.reply` / `tickets.manage`), staff answers and closing from the panel mirrored into the thread (hook in `TicketNotifier`), optional reading of thread messages through the gateway (message content), flood limits of the web form, message source `discord` ("via Discord" in the ticket views), scheduler task `discord.ticket_threads`, migration `2026_12_07_000170_create_discord_ticket_threads`.
- **Giveaways and role panels** ([DISCORD.md](DISCORD.md#giveaways)): giveaways with "Enter"/"Leave" buttons, requirements (linked account, active service, Discord role), throttled entry counter, one-time cryptographically fair draw by the scheduler (`discord.giveaways`), winner announcement that pings only the winners, end now, cancel and reroll in Admin → Discord → Giveaways and with `/giveaway` (linked staff with `discord.manage` only); self-service **role panels** with buttons, a select menu or emoji reactions (gateway), unique mode, per-member rate limit, and a role safety check (exists, not managed, below the bot, no dangerous permissions) when saving and – cached for five minutes – on every click; migration `2026_12_07_000180_create_discord_community_tables`, settings group "Giveaways & role panels".
- **Changelog** (Marketing → Changelog, `nx_changelog_entries`): entries with version, category (new, improved, fixed, security), Markdown text, draft/published and scheduled publication; public page `/changelog` with pagination and a footer link (Settings → Marketing → Changelog).
- **Announcements in Discord** ([DISCORD.md](DISCORD.md#announcements-blog-changelog-and-manual-posts)): blog posts and changelog entries are posted when they become public, edited when they change and removed when deleted or set back to draft (scheduler task `discord.news` for scheduled entries); manual announcements with preview, edit and delete in Admin → Discord → Announcements (`nx_discord_announcements`, audit-logged); per kind a channel, a switch and at most one mentioned role.
- **Status in Discord**: a status board message kept up to date (scheduler task `discord.status`, hooks in Admin → Status page), one message per incident or maintenance with its latest update, the state of the status page as bot status, and the commands `/status` and `/changelog`.

### Added (locations)
- **Developer documentation** ([API.md](API.md)): page `/developers` with search, introduction, authentication and scopes, conventions, the guide *AI and MCP* and every endpoint (scope, parameters, body fields, MCP tool, curl example) – generated from the OpenAPI endpoint table, German and English, linked from Account → API tokens. Files for AI tools: `/llms.txt`, `/llms-full.txt`, `/api/v1/openapi-read.json` (GET endpoints without access data) and `/developers/skill.md`.
- **MCP server for AI assistants** ([MCP.md](MCP.md)): `/mcp/read` (read tools) and `/mcp/write` (all tools) with the existing API tokens; one tool per REST endpoint (access data and binary downloads excluded), filtered by the token's scopes and the staff permissions; tool calls run through the REST endpoint (same validation, limits and audit log, `via: mcp`). Write tools return a summary and a signed confirmation token first; the confirmed call uses it as idempotency key. Setting *Enable the MCP server for AI assistants* (`api.mcp_enabled`, off by default).
- **WhatsApp community / channel** ([MARKETING.md](MARKETING.md#whatsapp-community-or-channel)): Admin → Configuration → Marketing → *WhatsApp community* takes the invitation link of a WhatsApp community (`https://chat.whatsapp.com/…`) or channel (`https://whatsapp.com/channel/…`); other addresses are refused. With a link the panel offers the join page `/whatsapp` (benefits, button, QR code for desktop visitors, privacy notes), a dashboard widget (hideable by the customer), a footer link on the website and a button on the status page – each place can be switched off. Only links: nothing is sent to WhatsApp and no WhatsApp API is used.
- **Prepared WhatsApp posts** ([MARKETING.md](MARKETING.md#prepared-whatsapp-posts)): WhatsApp has no API for posting to channels, so the panel prepares a ready-to-post text (German or English, WhatsApp formatting) for every update of a published maintenance or incident, every public blog post and changelog entry, notifies staff with the new permission `whatsapp.post` in the bell and lists the texts under Marketing → WhatsApp posts with *Copy text*, *Mark as posted* and *Skip* (audit-logged). Scheduler task `whatsapp.posts`; migration `2026_12_11_000200_create_whatsapp_posts` (grants the permission to roles with `status.manage` or `content.manage`).
- **Holo AI blog** ([MARKETING.md](MARKETING.md#holo-ai-blog-guide-page)): Admin → Configuration → Marketing → *Holo AI blog* takes the embed code (or script address) of Holo AI (tryholo.ai). The guide page `/ratgeber` (navigation, footer, sitemap, robots.txt) shows Holo's SEO articles in the website design with its own stylesheet; only Holo embed scripts are accepted and only this page's Content Security Policy allows the script origin.
- **Legal texts** ([CONFIGURATION.md](CONFIGURATION.md#legal-texts-adminlegal-permission-settingsgeneral)): Admin → Configuration → Legal texts writes imprint, privacy policy and terms in Markdown; they are published as `/impressum`, `/datenschutz` and `/agb` (also without website, with "Last updated", sitemap and robots.txt) and replace the external legal URLs in all links. The imprint form offers a § 5 DDG draft from the company details; texts with its placeholders are refused.
- **Game server locations from Pterodactyl** ([LOCATIONS.md](LOCATIONS.md#game-server-locations-from-pterodactyl)): switched on under Sales → Locations, the panel takes over every Pterodactyl location with a node outside maintenance mode and offers it in every game server product of that panel (hourly and on demand) – no product needs editing. Admin edits of the locations and products saved by hand are respected. Scheduler task `locations.pterodactyl`; migration `2026_12_18_000210_pterodactyl_locations`.
- **Locations (data centres)** ([LOCATIONS.md](LOCATIONS.md)): servers and services in other countries, e.g. KVM, game servers or cloud storage in Finland. Admin → Sales → Locations (country with flag, city, description, sort order, active) and per product the offered locations with their own integration (e.g. a second Proxmox cluster) and placement values (node, storage, template, IP pools, Pterodactyl location, Hetzner data centre, Plesk plan, Nextcloud group). The shop shows the locations on the cards and lets the customer choose on the order page; the choice is validated on the server, kept in the cart, checked again at the checkout, stored with the order item and the service ("Location: Helsinki (Finland)") and used for the precheck and the provisioning. Package changes stay in the location. REST API: `locations` in products, `options.location` for orders, `location` in order items and services. Migration `2026_12_10_000190_create_locations`.

### Fixed (refused Discord bot token)
- A bot token refused by Discord (401) filled the log: each role sync was
  retried five times and queued again every 30 minutes. Now the refusal is
  remembered and role sync, message deliveries and the gateway pause until a
  new token is saved or *Check the token again* in Admin → Discord succeeds;
  waiting messages are delivered afterwards. Other refusals of a role sync
  (403) are noted at the link instead of retried.
- Gateway: a non-blocking TLS read that does not complete a record yet is no
  longer treated as a lost connection.

### Fixed (Admin → Discord on Plesk)
- Admin → Discord answered 500 on Plesk: the page checked with is_file()
  whether the PHP command line binary exists, which Plesk's open_basedir
  forbids outside the webspace. The path is now derived without file access.

### Added (Discord gateway on Plesk)
- `bin/nebrix discord:gateway --max-time=<seconds>` runs the gateway from a
  scheduled task (Plesk, shared hosting) instead of a long-running service:
  only one worker at a time (lock file), the session is handed over to the
  next run and resumed, a run ends at once while the gateway is switched off.
  Admin → Discord shows the command with the paths of the installation and
  warns when no worker is connected. See DISCORD.md and INSTALLATION.md
  (Plesk, step 9).

### Fixed (Discord interactions endpoint)
- The check of the developer portal ("interactions endpoint URL could not be
  verified") works as soon as the public key is saved: PING is answered while
  the commands are still switched off and in maintenance mode, a repeated PING
  is answered again, and forged requests always get 401 (no 429 rate limit
  answer any more). Admin → Discord shows the last valid and the last refused
  request with the reason; see "The interactions endpoint URL could not be
  verified" in DISCORD.md.

### Security (review of the Discord bot)
- The bot credentials (public key, bot token, server, client secret) need `settings.system` besides `discord.manage`, the ticket settings `tickets.manage`: a Discord manager could otherwise have set their own signing key and acted as any linked user.
- Staff actions from Discord need `admin.access` and – when required for staff – two-factor authentication, like the admin area; role permissions are re-read in the long-running gateway worker.
- Role panels refuse the panel's own roles (ticket support role, account-link roles) and further moderation permissions (Manage Threads, Manage Nicknames, View Audit Log, Mute/Move Members, Manage Events/Expressions); the bot ID cache is bound to the token.
- Ticket threads stop and remove the member when the Discord account is no longer linked with the ticket owner (unlink, relink, block).
- Messages removed and published again with the same content are posted again; deliveries that failed for temporary reasons are retried (`discord.retry_messages`); giveaway draws end and pick winners in one transaction; foreign reactions on role panels queue at most one job per member and minute; interaction tokens are redacted from connection errors; the gateway connection ends within a minute when it is switched off or its credentials change; customer details on the giveaway page need `customers.view`.

### Changed (customer panel redesign)
- **Design foundation and application shell**: design tokens (`--ui-*`, dark and light theme) in `public/assets/css/ui.css`, self-hosted Inter, Lucide icons, default brand colours violet/cyan (a configured branding keeps its colours); collapsible sidebar with grouped navigation (Overview, Products, Finances, Support, Account), tooltips while collapsed, mobile drawer, remembered state; top bar with search (Ctrl+K), cart, notifications, theme menu and profile menu; breadcrumbs and page headers. Navigation is defined once in `Nebrix\Shell\CustomerNavigation` / `AdminNavigation`. Plan and component reference: [REDESIGN_PLAN.md](REDESIGN_PLAN.md), [COMPONENT_ARCHITECTURE.md](COMPONENT_ARCHITECTURE.md), [INTERFACE.md](INTERFACE.md).
- **Finances**: new **Wallet** page `/wallet` (balance, added/spent in 30 days, paginated credit history, open top-up invoices, top-up and gift card forms, switch for automatic payment from credit via `POST /wallet/auto-pay`); `/invoices` with KPI row, status tabs with counts, year filter and bulk payment bar; invoice page with gateway cards; `/transactions` with type filter and pagination; `/orders`, payment methods and gift cards restyled. The old anchor `/invoices#top-up` keeps working. No payment route, field name or webhook changed.
- **Support tickets**: `/tickets` with status chips (counts) and subject search (`?status=`, `?q=`, own tickets only), stacked list, conversation view with reply composer and attachments, rating card, confirmed close.
- **Account**: shared sub-navigation, breadcrumbs and page headers on every account page; new **Settings** page `/account/settings` (`Customer\SettingsController`, audit action `account.settings_updated`): language, theme (light / dark / follow the device – `nx_theme` cookie, per browser), automatic payment from credit, dashboard reset. Language and automatic payment moved there from the profile (the profile form ignores them unless sent). Security page with readable device summaries (`Nebrix\Auth\UserAgentSummary`), team member cards, e-mail settings as switches, SSH keys, API tokens, referral and partner pages with stacked tables and KPI cards.
- **Notification center** `/notifications` as the generic list component with unread badge; help center and status page show "Back to the panel" for signed-in users.
- Destructive forms carry `data-confirm`: with JavaScript a dialog, without it the browser's own confirmation.
- **Dashboard**: compact welcome strip, four KPI cards with real values (active services, wallet balance, open invoices, open tickets), quick actions, service categories, the first six services as cards, one **finance card** (balance, monthly costs, automatic payment; tabs open invoices / upcoming / transactions), **activity feed** (`Nebrix\Dashboard\ActivityFeed`) and system status. The widgets `invoices`, `payments` and `credit` are merged into `finance`, `news` into `status`, `figures` is dropped (its numbers are in the KPI row and the finance card); stored dashboard layouts are mapped. The only trend is the spending of the last 30 days against the 30 days before and appears only with real history.
- **Service list** `/services`: filter bar (search, category, tag), status chips with counts, cards or table with one row menu, compact bulk bar. **Service detail**: page header with status and actions, tabs, confirmation dialog for destructive actions. **Store and cart** on the same components.
- Lists become compact cards on phones (`.ui-table--stack.ui-table--cards`, `data-cell`), one tab script for link and button tabs (`ui/tabs.js`), menus leave clipping containers (`ui/menu.js`), `noscript.css` for tab panels without JavaScript.
- No migration, setting, permission, scheduler task or mail template was added for the redesign.

### Security (review of the customer panel redesign)
- Independent review of the redesigned pages: no finding that exposed other customers' data or changed a payment form. Fixed: the year filter of the invoice list sent a list index instead of the year; signing out was unreachable without JavaScript (now offered in the sidebar, and menus open through CSS until `ui/menu.js` has taken over); "Follow the device setting" is stored as its own choice so it survives when the operator's default theme is light or dark; the credit history no longer loads the staff e-mail address (only a "booked by our team" flag); the bulk payment bar appears only when the filtered list contains a selectable invoice; the confirmation dialog keeps the pressed button's name, value and `formaction` in browsers without `requestSubmit` and ignores a stale close event; tab roles on the service page are set by `ui/tabs.js` instead of the markup.
- Second review (dashboard and service list): no access to data of other accounts. Fixed: the activity feed printed the stored suspension reason of a service, which can hold internal staff notes (now only the unpaid renewal is explained with a fixed text); a service ended by a refund or a failed order was reported as "Cancellation received" (now "Order cancelled"; cancellations come from the customer's cancellation records); the spending trend appeared without history older than the compared period; the overdue total added invoices of other currencies; category counts ignored the active filters; ended services shared by another account were shown; console link and bulk selection ignored the customer group setting "may manage services" (the server refused the request anyway).
- Customers now see the priority of their own tickets, including a priority changed by staff, and all reasons of credit bookings on the wallet page (staff: reasons entered for a credit adjustment are visible to the customer).

### Added (server software variants, software change, game catalog preset)
- **Server software per game from Pterodactyl** (Admin → Games → game → *Server software*): load the eggs of an integration (1.x per nest, 2.x by search), offer selected eggs as variants (e.g. Vanilla, Paper, Purpur, Spigot, Forge, Fabric, BungeeCord, Velocity) with display name, description, minimum memory, default, Docker image and mod installer loader; *Sync again* refreshes egg data and marks vanished eggs unavailable (never deleted).
- **Choosing the software when ordering**: game pages, package cards, configurators, store and cart show a "Server-Software" select when more than one variant fits; validated on the server (also inside the order transaction); shown on order items, invoices, services and admin pages; provisioning uses the variant's egg, nest, image and egg defaults (a product's own egg still wins); packages below a variant's minimum memory don't offer it.
- **"Software wechseln"** on the customer game server page and the admin service page: queued job sets egg, startup, image and environment and reinstalls the server; warning and backup offer first; refused while other tasks run; progress in the live status; audit-logged.
- **Game catalog preset** (Admin → Games → *Import preset*, CLI `games:import-preset --integration=ID [--location=ID] [--dry-run]`): 16 games with German texts, placeholder covers, query and mod settings, packages, configurators and prices (monthly, quarterly −5 %, annually −10 %); eggs matched by name and aliases, unmatched games created inactive, nothing existing overwritten.
- Mod installer loaders Velocity, BungeeCord and Waterfall; fix for palette PNG uploads breaking WebP/AVIF image variants. Migrations `2026_11_30_000140`–`000142`. See [GAMES.md](GAMES.md).

### Added (deleting and archiving products and games)
- **Delete products** (Admin → Products): a confirmation page shows where a product is used; never used products are deleted permanently (and removed from coupons, sales, add-ons and bundles, which are deactivated when nothing is left), products in use are **archived** – no longer orderable anywhere, hidden from the product list (tab *Archived*) and pickers, while services keep renewing and can change to other packages; *Restore* brings them back inactive. An order placed in between turns a deletion into archiving.
- **Bulk deletion** with game/category filter and a confirmation page per product (max. 200 per request).
- **Delete games**: unused games are deleted with their products, server software variants and cover images; games in use can only be deactivated.
- REST API `GET /api/v1/admin/products` returns `archived_at` and filters with `?archived=0|1`. Migration `2026_11_30_000150_add_product_archive`. See [CATALOG.md](CATALOG.md).

### Security (review of deleting and archiving products)
- Deleting a coupon's last product keeps the coupon restricted (it matches no product) instead of turning it into an "all products" coupon – also for "forever" coupons applied to package changes of existing services.
- Coupon, sale, add-on and bundle pickers always keep the selected products (also archived ones and beyond 500 entries); a coupon with products can only become an "all products" coupon through the explicit choice.
- The delete page shows services, customer e-mails and order numbers only with `services.view`, `customers.view` and `orders.view`.
- Game deletion only handles the products shown on the confirmation page and audits each product immediately; every bundle that loses a product is deactivated.
- Cart items and product saves that race with a deletion get the normal "not available" / "no longer exists" message instead of a server error or orphan price history.

### Security (review of server software variants and the catalog preset)
- Game servers keep the minimum memory of their server software: configurator targets are checked with the configuration that applies, software and package changes block each other, queued package changes and the software change job re-check the minimum.
- A software change records its steps (startup applied, reinstalling); retries only repeat the reinstall, the service shows the software that is really on the server, and a failed change can be repaired by reinstalling the same software. Status updates only move forward, so an expired change cannot be revived.
- All Pterodactyl server statuses are interpreted (`reinstall_failed`, `restoring_backup`, unknown values keep waiting) for software changes and backup restores.
- Saving server software is atomic; the preset import audits partial runs; database errors are no longer shown to staff.
- Software changes share the reinstall limit (3 per hour, only queued changes count) and pause destructive server actions while they run; user-editable startup variables (e.g. server name, passwords) are carried over.

### Added (game catalog, AI texts)
- **Game catalog** for Pterodactyl game servers (Admin → Games): games with image, description, egg/nest, Docker image, environment and minimum resources; products belong to a game; the website and the store first show a game picker ("ab X €/Monat", sold-out state) and then the packages and the configurator of the chosen game (`/products/gameserver/{game}`); the game is stored on order items and services; provisioning uses the game's egg unless the product sets its own. Correct singular/plural forms in resource lists ("1 Datenbank", "2 zusätzliche Ports"), styled configurator sliders and a readable single billing cycle. Migration `2026_11_30_000080_create_games`. See [GAMES.md](GAMES.md).
- **AI texts for staff (ChatGPT / OpenAI Responses API)**: AI text studio (Admin → AI texts) and "Mit KI erstellen" in the blog, landing page, newsletter, product, help article and canned response forms – drafts are only inserted after review, nothing is saved automatically; daily token budget, per-user limit, usage log without texts, permission `ai.use`, encrypted API key, no customer data sent. Off by default; tested against a mocked API only. Migration `2026_11_30_000090_create_ai_usage`. See [AI_TEXTS.md](AI_TEXTS.md).

### Security (review of the interface frame, dashboard, live status and performance)
- Live status streams: per-user and per-network start limits, no takeover of a slot younger than 5 s, a global cap on open streams (`live.max_streams_total`), refusals with 429 and a polling fallback; migration `2026_11_30_000124_add_live_stream_acquired_at`.
- Game console: sessions bound to user and mode, permissions re-checked before every command, power signal and token refresh and at least every 120 s (lost rights close the relay or make it read-only), at most 2 h per session; admin-only Wings events (install output, detailed daemon errors) are hidden from customers.
- Web Vitals beacons need a matching `Origin`; admin page types only count from staff sessions.
- Staff notifications are only shown while the reader holds the permission they were created for; the admin command palette no longer stores search results (customer data) in the browser and its history is cleared on the sign-in page and after 401/403.

### Added (performance)
- Cached public catalog with fingerprint-based invalidation (website pages 22–29 ms/92 queries → 5–6 ms/3 queries on the demo data), fewer queries on the store, admin dashboard and admin service list, responsive AVIF/WebP image variants with `srcset` and lazy loading, Brotli/gzip and long-lived caching of versioned assets, ETag/304 for guest website pages, masked CSRF tokens, Web Vitals measurement without personal data with an Admin → Performance page, and production checks (OPcache, Twig cache, class map, image formats, compression). Migrations `2026_11_30_000130`–`000132`. See [PERFORMANCE.md](PERFORMANCE.md).
- Fix: images narrower than 10 px (e.g. a 1×1 PNG) got variant files whose names the variant name pattern rejected, so they were never listed, served or deleted with the image; variant names and routes now accept every width from 1 px (still without leading zeros).

### Added (live status and game-server comfort)
- Live status via server-sent events (polling fallback) with pulsing power dot, progress bars for setup, reinstall, backups/restores, snapshots and package changes, a live game-server console through the console proxy (Pterodactyl client API key), a "Jetzt spielen" section with address, players, version and ping (Minecraft ping, Steam A2S), and a Modrinth mod/plugin installer for Minecraft. Migrations `2026_11_30_000120`–`000123`. See [LIVE_AND_GAMES.md](LIVE_AND_GAMES.md).

### Added (interface frame)
- Command palette (Ctrl/Cmd+K) for customers and staff with scoped search; app-like navigation (prefetch via speculation rules, view transitions) and toasts instead of flash boxes; notification center with bell, unread badge and pages for customers and staff; mobile bottom navigation in the customer area; micro-animations (all off under reduced motion); empty states and skeletons; a customer transactions page. Migrations `2026_11_30_000100_add_search_indexes`, `2026_11_30_000101_create_user_notifications`. See [INTERFACE.md](INTERFACE.md).

### Added (customer dashboard and service cards)
- Visual service cards (game cover, OS logo, status, copy buttons for IP, IP:Port, hostname and SSH command, card/table view), CPU/RAM mini graphs, nicknames/colors/tags with search and tag filter, a customizable dashboard (show/hide/reorder widgets, keyboard alternative), an onboarding checklist, upcoming payments with the expected payment method, a 12-month spending chart on the invoices page, and bulk start/stop/restart and bulk payment of own invoices from account credit. Migrations `2026_11_30_000110`–`000112`. See [DASHBOARD.md](DASHBOARD.md).

### Security (review of the game catalog and the AI texts)
- Products of an inactive game can no longer be ordered anywhere (store, cart, REST API, package and resource changes); existing services keep running and renewing.
- A game's Docker image and environment are only applied together with the game's egg.
- The AI token budget fails closed: no retries after a read timeout, failed or pending requests keep their reservation unless certainly not processed, input tokens are estimated from UTF-8 bytes.
- The AI preview needs AI texts switched on, is limited to 20,000 characters and 30 previews per minute; Markdown emphasis and headings are parsed in linear time (blog, landing pages, newsletter, help center).

### Security (review of the marketing, support, server, orders and finance areas)
- **Orders**: coupons on the first payment are a share of what the first payment really costs, so a domain's first-year price plus a coupon can no longer produce negative lines; negative lines, orders and invoices are refused and no gateway accepts totals ≤ 0. Withdrawing an add-on cancellation is refused once the next renewal was issued without it; first-period bundles keep permanent promotions for renewals; duplicate add-on keys, uncapped proration and double checkouts are closed; a permanent bundle discount ends when another service of the bundle ends; optional cap for first-period discounts (`orders.first_period_discount_cap_months`). Migration `2026_11_30_000025_add_bundle_partners`.
- **Server self-service**: after a snapshot rollback (and a backup restore) the current package and the service's addresses are re-applied before the guest starts (otherwise released IPv4 addresses or bigger resources came back); snapshots older than a package change or address removal cannot be restored; customer-group restrictions of the owner also apply to team members on snapshots, rDNS and DNS; rate limits and short caching for pages reading external APIs; PTR records are removed when an address is released. Migration `2026_11_30_000054_add_snapshot_rollback_review`.
- **Fraud check**: gift card purchases are assessed (codes are held for review), and orders paid with freshly funded credit score higher. Migration `2026_11_30_000073_add_invoice_fraud_review`.
- **Finance**: gift card chargebacks suspend the redeeming account in debt; charged-back invoices no longer count for reseller tiers; partner payouts are re-checked before approval, export and payment, exported payouts cannot be rejected (re-export instead), staff cannot change their own partner status; bank entries are deduplicated by bank references only; gift cards paid twice stay valid after refunding the duplicate; self-referrals are detected by network, IBAN, billing address and saved payment methods. Migrations `2026_11_30_000065_create_partner_suspensions`, `2026_11_30_000066_add_referral_review_columns`.
- **Support**: attachments download with the extension of their detected type and without bidi characters, daily upload quota per customer, personal reply addresses expire, status subscriptions are limited per /24 and keep a pending link.
- **Marketing**: newsletter confirmation mails are limited per normalised address, per recipient domain and in total, the CAPTCHA is checked first, pending sign-ups no longer overwrite consent evidence, uploaded images are stripped of Exif/GPS/XMP/IPTC metadata. Migration `2026_11_30_000033_add_newsletter_pending_requests`.

### Added (automatic payments, team access, fraud check)
- **Saved payment methods** (Stripe card, optionally SEPA direct debit) and **automatic renewal payments** with them: off-session charges one day before the due date, at most one charge per invoice and attempt (reserved attempts, fixed idempotency keys), card retries, SEPA pre-notifications, customer e-mails for declines and authentication requests, webhooks for SEPA results, detached methods and revoked mandates; migration `2026_11_30_000070_create_saved_payment_methods`.
- **Team access**: customers invite colleagues with permissions (view, manage, access data, invoices) for all or selected services; contract actions stay with the owner; migration `2026_11_30_000071_create_account_members`.
- **Fraud check** for paid orders (throw-away e-mails, payment vs. billing country, shared IPs, chargebacks, new accounts with high values, order bursts) with the review queue Orders → Order review; migration `2026_11_30_000072_add_order_fraud_review`.
- Translations, routes and settings can be split into area files (`resources/lang/<code>/*.php`, `config/routes/*.php`, `config/settings/*.php`).

### Added (global sales, wide package card)
- **Global sales** (Admin → Sale campaigns): percentage for all products, categories or selected products within a period, permanent or for the first billing period; never added to a product promotion (the higher one wins); stored with the order item; site-wide banner with countdown, notice in the shop, sale name and previous price (§ 11 PAngV) on the product pages; migration `2026_11_29_000020_create_sales`.
- The last package of a tab is shown as a wide card (name and price, features in two columns, order button).

### Added (website catalogue: product lines, promotions, slots, domain prices)
- Product menu with groups and sub-menus; product lines as tabs (*Configurator* / *Packages* per line); package cards with *Configuration* and feature sections (`# Heading` lines); configurator layout with sliders and a summary; sold-out products shown with a disabled button and *Available again soon*; advantages per page from the settings.
- **Promotions**: percentage for orders within a period, permanent for the ordered service (renewals, later resource changes); promotion banner, saving and previous price per § 11 PAngV from the new **price history**; admin fields with time zone handling.
- **TeamSpeak slot configurator** (slot steps and step price) and **resource changes of configured services** (servers and TeamSpeak) through the upgrade/downgrade flow: prorated upgrade invoice, downgrade at the end of the period, no stock movement, promotion kept.
- **Domain first-year prices** for registrations and transfers (one-time discount or surcharge, renewals at the product price); the TLD import sets renewal, registration and transfer prices separately; domain page with the six popular endings as cards (registration/renewal price, *Sale*, availability for a searched name), and a paged list with registration, renewal and transfer prices.
- Migration `2026_11_29_000019_add_website_catalog`.

### Added (public website, server configurator, TLD import)
- **Public website** at `/` (can be switched off): start page with original isometric illustration, domain search, product overview, feature highlights, order steps, Trustpilot reviews (two-click TrustBox, CSP extended only on that page) and partner/API section; product pages per category with packages, technical data and prices incl. VAT (§ 19 UStG note for small businesses), domain page with availability check (rate-limited) and all endings, "About us" page; dark design in the brand colour, responsive, no third-party resources by default; settings group *Public website*; `robots.txt` opens the public pages.
- **Server configurator** for KVM and LXC products: customers choose cores, memory and disk within staff-defined ranges; price calculated on the server (order page, order, invoice, renewal), validated range/step, resources passed to the service configuration; configurator tab on the website, ranges and order options in the API.
- **Import TLDs** from the SKRIME price list (Admin → Products): preview, markup in % and fixed, rounding, minimum price, cost limit, TLD filter, optional re-pricing; never deletes; audit-logged. The customer store shows the popular endings and a search when there are many.
- Sign-in keeps the query of the page that required it (e.g. a configuration chosen on the website); order pages take non-secret options from the address (e.g. the domain found by the domain search).

### Added (TeamSpeak over SSH, Redis)
- **TeamSpeak ServerQuery over SSH** (encrypted, TeamSpeak 3.3+/6, port 10022): password login with the ServerQuery credentials, pinned host key (required), selectable per integration next to raw TCP; changing the connection type requires the password again.
- **Redis** as optional store for sessions and rate limits (`SESSION_DRIVER`, `RATE_LIMIT_DRIVER`, `REDIS_URL`, new dependency `predis/predis`): atomic Lua scripts, hashed keys, TTL-based expiry, revoked sessions are never written back; Docker Compose profile `redis` (password, `noeviction`); drivers and Redis status on the system page; CI runs the Redis tests against a Redis service.
- SSH host key comparison accepts RSA keys reported with their signature algorithm (`rsa-sha2-256/512`) – previously RSA-only hosts could never be pinned.

### Added (SKRIME domains)
- **SKRIME** as second domain registrar (sandbox or live, API key encrypted): availability check, registration and transfer with the customer as registrant, auto renewal after activation, name servers, auth code on request, suspension/termination through auto renewal; premium domains refused, `.eu` registrant rule checked before the order (all registrars). Domain products can use INWX or SKRIME.
- Registrar interface: auth codes are fetched only on request; registrars that take the registrant inline receive the contact data.

### Added (security alerts, PayPal tokens, location evidence)
- Security e-mails (EN/DE) when sign-in is locked after failed attempts and when the correct password was entered with a wrong two-factor code; at most one per kind and account every 6 hours.
- PayPal access tokens are cached encrypted until shortly before they expire and renewed once after a 401 (new table `nx_cache`, pruned by `maintenance.cleanup`).
- OSS location evidence: the country of the payment method (Stripe card/bank country, PayPal account country) is stored with paid invoices; contradictions with the billing country are flagged, filterable and marked as checked by staff (migration `2026_11_29_000018`).

### Added (Proxmox: IPv6 pools and LXC root passwords)
- **Static IPv6** from IPv6 pools (single addresses of an on-link prefix, link-local gateways, up to 4096 per pool) for VPS and LXC, alongside IPv4 pools; SLAAC stays the default.
- **LXC root password reset** without reinstalling (optional): SSH to the node with a panel-generated key restricted to the forced command `resources/proxmox/nebrix-lxc-passwd` (ownership marker checked on the node, password on stdin, pinned host keys).
- Integration forms accept multi-line private SSH keys and check their format; customer-facing action messages are translated into German.

### Added (Hetzner: disk wiping and server auction)
- **Automatic disk wiping** of returned Hetzner servers (opt-in per integration): rescue system with a panel-generated Ed25519 key only, pinned rescue host key, wipe script over SSH (*full*: NVMe format / SSD discard / HDD overwrite; *quick*: signatures and disk edges), progress log, 3 boot attempts, return to the pool only after a successful wipe; queue with retry on the integration page, scheduler task `hetzner.wipe`, migration `2026_11_29_000017`, new dependency `phpseclib/phpseclib` (SSH).
- **Server auction** (*market* mode): buys the cheapest auction server within the product's maximum price, minimum memory/disk, CPU text and location; idempotent by order comment, next offer after a cancelled order (at most three), waits while nothing matches.
- Hetzner firewall left by a suspension is cleared before a wipe and when a pool server is assigned (previously a terminated suspended server kept dropping all traffic for its next customer).

### Added (upgrades and downgrades)
- **Package changes** between products of the same upgrade group: upgrades are invoiced prorated for the rest of the paid period and applied through the queue after payment, downgrades take effect at the end of the paid period with the next renewal at the new price; withdraw, expiry of unpaid upgrade invoices, follow-up invoice when a renewal was paid in between, stock reservation, coupon and customer-group discounts kept.
- Remote changes for Proxmox (CPU, memory, swap, network rate, disk growth), Pterodactyl (build limits), TeamSpeak (slots), Nextcloud (quota) and Plesk (service plan switch).
- Customer page *Upgrade or downgrade*, staff change (also without invoice) with history and retry, REST API `GET/POST /services/{id}/package`, e-mail "package changed" (EN/DE), scheduler task `services.package_changes`, migration `2026_11_29_000015`.

### Added (coupons and refer a friend)
- **Coupon codes** (Sales → Coupons): percent or fixed discounts on the first invoice or permanently on renewals, validity dates, product restriction, total and per-customer limits, new-customers-only option; price preview on the order page (rate-limited), `coupon` field in `POST /api/v1/orders`, release of the use when an unpaid order is cancelled, list of uses per coupon.
- **Refer a friend**: personal referral link and code per customer, code field on the registration form, reward as account credit (optional welcome credit for the new customer) after a payment with real money of at least the minimum amount and a holding period; refunds reset the referral, monthly limit per referrer, sign-ups from the referrer's own IP address are held for staff review (Customers → Referrals); e-mails in English and German; hourly scheduler task `referrals.process`.
- Migration `2026_11_29_000014` (additive).

### Fixed (system test of the Docker installation)
- Docker build: the composer stage failed on the missing `pdo_mysql` extension of the composer image; it is now ignored there (the runtime image installs it).
- New `.dockerignore`: `.env`, `.git`, local `vendor/`, tests, logs and runtime data are no longer copied into the image (previously a `.env` next to the Dockerfile would have ended up in the image).
- docker-compose: worker and scheduler no longer report "unhealthy" (the image's Apache health check does not apply to them); the console service checks its own port.
- German interface completed (over 1,000 texts: customer area, administration, settings, product fields, permissions, help texts) with a test that keeps every interface text translated; visitors get their browser language; tax rates and discounts are formatted per language ("19 %", "7,5 %"); amounts no longer wrap in tables.
- Order form: the tax line shows the rate that is actually charged (0 % for reverse charge) instead of the product's rate.
- Invoice lines, renewal descriptions, refund lines and e-mail dates are written in the customer's language and date format.

### Security (billing, contracts and backups)
- Fourth independent review; all findings fixed with regression tests: rejected or replaced cancellations no longer terminate the service (the end date is removed, only scheduled declarations are executed), customers can only take back their own automatic cancellations, staff cannot set past end dates, already cancelled services are not offered again; open invoices of cancelled or ended services are not paid automatically from credit or reminded; reverse charge requires a company name matching the VIES holder name, and a VIES outage keeps an earlier confirmation; per-network and per-recipient limits on the public cancellation forms; distinct number prefix for correction documents; backup listing failures no longer hide power actions; voided unpaid invoices no longer promise a refund; invoice documents are generated after the transaction by the mail worker; existing customers keep manual payment until they opt in.

### Security
- Removed committed secrets from the working tree (they remain in the history and must be rotated by the owner), insecure Docker defaults and phpMyAdmin.
- Fixed the legacy vulnerabilities documented in AUDIT.md (session token design, impersonation, SSH command execution, unverified PayPal IPN, double-spend race, CSRF, XSS, IDOR, open redirects, SSRF, unprotected cron endpoints, plaintext third-party credentials).
- Independent security review of the new code; all reported findings were fixed: TeamSpeak port reservation and safe adoption, revoked sessions cannot be resurrected, Proxmox guest ownership marker, staff role-escalation guard, atomic rate limiting, refund/chargeback reversal, refund idempotency keys, atomic TOTP/recovery code use, password confirmation for enabling 2FA, IPv4-embedding IPv6 ranges blocked, free renewal settlement, raw PayPal webhook verification.
- Second independent review of the infrastructure features; all findings fixed: domains cannot be taken over by another customer (registrant ownership, duplicate checks) and transfers activate only after completion (with a deadline); one Plesk subscription per domain; Hetzner ownership checked live before every action, rescue system deactivated before installations, full firewall backup, safe pool prefixes, test-mode orders replaced by real orders; console proxy with backpressure, per-IP/per-user/handshake limits, loopback default and memory limit; stricter legacy ownership (Proxmox host name, Pterodactyl identifier); atomic reinstall, provisioning retry after completed jobs, cloud-init fallback only with a cloud-init drive, IPv6 `Host` header for console upstreams.

### Removed
- Legacy RED-Host code paths: Venocix, Plesk and paysafecard/Boltlayer integrations, the PayPal IPN handler, HTTP cron endpoints, support-PIN login, the Discord bot API.
- Archived/unused dependencies (`paypal/rest-api-sdk-php`, duplicate Proxmox and TeamSpeak libraries).

### Known limitations
- Integrations and payment providers were tested against stateful fakes only; live/sandbox verification is pending. This includes Proxmox/Pterodactyl backups and the EU VIES service.
- XRechnung files are validated against the CII XSD in the tests; the official EN 16931/XRechnung Schematron rules (KoSIT validator) have not been run yet.
- Built-in EU VAT rates reflect the state of November 2026 and must be kept current (`tax.rate_overrides`). Tax and legal texts are technical defaults, not legal advice.
- SKRIME was tested against a fake of its documented API and the public live endpoints only; no real order was placed.
- The LXC password forced command was tested with a simulated `pct` and a local SSH server, not on a Proxmox node.
- Hetzner: automatic disk wiping and server auction orders were tested against a simulated Robot API and a local SSH server, not on Hetzner hardware.
- Tested against mocks/fakes only: lexoffice, the Claude API (AI assistant), Discord direct messages and the staff channel webhook, the inbound e-mail webhook (simulated requests), SKRIME/INWX DNS records, Proxmox snapshots/graphs/SSH keys/additional interfaces, Hetzner Robot reverse DNS, unsubscribe headers (local fake SMTP server). The DATEV file was not imported into DATEV, the SEPA file not validated against the XSD, the bank CSV presets not checked with real bank exports.
