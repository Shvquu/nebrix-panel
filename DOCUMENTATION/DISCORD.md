# Discord bot

The panel runs its own Discord bot. Customers use slash commands on your
server, and the panel posts announcements, status changes and other messages
to your channels. The account link (OAuth2) and the automatic roles are
described in [INTEGRATIONS.md](INTEGRATIONS.md#discord-account-link-and-roles);
the bot uses the same application, bot token and server.

> **Testing note.** The bot was tested against a simulated Discord API
> (recorded requests, signed interactions with our own key pair, a scripted
> gateway connection). It has not yet been run against the real Discord in
> this repository's test runs. Check the set-up below on a test server first.

## How it works

| Part | What it does | Where it runs |
| --- | --- | --- |
| **Interactions endpoint** `POST /discord/interactions` | Slash commands, buttons, select menus and forms. Every request is checked with the application's public key (Ed25519 over timestamp + body); invalid signatures get 401, requests older than 5 minutes are refused, every interaction ID is answered only once. | Web server (`app`) |
| **Gateway connection** `bin/nebrix discord:gateway` | A WebSocket connection to Discord for things that only exist there: emoji reactions, messages in ticket threads, the bot's status line. | `discord` service in `docker-compose.yml` |
| **Message queue** | Every channel message of the panel is stored in `nx_discord_messages` and delivered by the queue worker. Changing the content edits the message in place; a message deleted by hand is posted again with the next change; rate limits are retried later. | Queue worker (`worker`) |

Answers to commands are only visible to the member who asked (ephemeral),
unless a feature explicitly posts to a channel. Mentions are never resolved
unless the message lists them (`allowed_mentions`); `@everyone` and `@here`
are never pinged. User and admin texts are escaped before they are put into
Discord Markdown.

### Who may do what

- **Customers** are identified by the Discord user ID in the signed request and
  the confirmed account link (`nx_discord_links`). Commands only show the data
  of that one account; blocked accounts are treated as not linked.
- **Staff actions** in Discord need a linked panel staff account **with the
  matching panel permission** (e.g. `discord.manage`, `tickets.reply`). Discord
  roles and Discord permissions alone never authorize anything; they only hide
  staff commands from other members.
- **Admin → Discord** needs the permission `discord.manage` (granted to the
  Admin role by the migration). The bot credentials (*Account link & roles*:
  application, secret, bot token, server; *Bot & commands*: public key,
  gateway) additionally need `settings.system`, because they decide whom the
  panel trusts; *Tickets in Discord* additionally needs `tickets.manage`.
- Staff actions in Discord need the same as the admin area: a staff role with
  `admin.access`, a second factor when *staff must use two-factor
  authentication* is on, and the feature's permission. Role changes apply to
  the running gateway worker at once.
- Role panels never hand out roles the panel uses itself (support role of the
  tickets, roles of the account link) or roles with moderation or management
  permissions (including *Manage Threads*, which shows every private ticket
  thread).

## Set-up

1. **Developer portal** (https://discord.com/developers/applications), the same
   application as for the account link:
   - *Bot*: copy the token into Admin → Settings → Discord → *Account link & roles* (bot token).
   - *General information*: copy the **Public key** into *Bot & commands*.
   - *General information*: set **Interactions endpoint URL** to the URL shown
     in Admin → Discord (`<APP_URL>/discord/interactions`). Discord checks the
     endpoint when you save, so save the public key in the panel first (the
     check is answered even while *Answer slash commands, buttons and forms*
     is still off).
   - *Bot → Privileged gateway intents*: switch on **Message Content Intent**
     only if you want ticket thread messages to be read (see the ticket
     section); then switch on the matching setting too.
2. **Add the bot to the server** with the link in Admin → Discord (scopes
   `bot applications.commands`, with the permissions the features need). Move
   the bot's role above the roles it should hand out.
3. **Register the commands**: Admin → Discord → *Register commands* (again after
   switching features on or off, and after updates).
4. **Gateway**: switch on *Run the gateway connection* and start the worker:
   - **Docker**: the `discord` service (`docker compose up -d discord`).
   - **Plesk or other hosting without Docker / process supervisor**: a
     scheduled task every minute (*Websites & Domains → Scheduled Tasks →
     Run a command*, `* * * * *`). Admin → Discord shows the line with the
     paths of your installation to copy, e.g.
     `cd /var/www/vhosts/example.com/panel.example.com/nebrix && /opt/plesk/php/8.4/bin/php bin/nebrix discord:gateway --max-time=3600`.
     Only one worker runs at a time (lock file
     `storage/cache/discord-gateway.lock`); the others end at once. After
     `--max-time` seconds a worker closes the WebSocket without ending the
     Discord session and stores it; the next run resumes it, so the bot stays
     online and Discord replays the events of the gap (a stored session is
     tried for five minutes, then a new one is started). While the gateway is
     switched off, a scheduled run ends immediately. Needs
     `stream_socket_client()` in the PHP command line (not in
     `disable_functions`) and outgoing connections to port 443.
   - **systemd** (root server without Docker): `ExecStart=/usr/bin/php bin/nebrix discord:gateway`
     with `Restart=always`.

   Admin → Discord shows the connection state, the bot user and the last
   heartbeat, and warns when the gateway is switched on but no worker has been
   connected for three minutes. If Discord refuses the token or the intents,
   the worker waits until the settings change (a scheduled run waits until its
   time is up, so Discord sees at most one attempt per hour).

### Refused bot token (401)

When Discord answers 401 – the token was reset in the developer portal or
mistyped – the panel remembers it (a hash, in `nx_discord_state`) and pauses
role syncs, message deliveries and the gateway instead of retrying them.
Admin → Discord shows a red notice with where it was refused. Save a new
token (Developer portal → Bot → Reset token) and everything continues: the
messages that waited are delivered within 15 minutes, the roles at the next
sync. *Check the token again* asks Discord (`GET /users/@me`) and clears
the notice when the token works. Other refusals of a role sync (403 Missing
Permissions, role above the bot's role) are not retried either; they are
shown at the customer's Discord link.

### "The interactions endpoint URL could not be verified"

When the URL is saved, Discord sends a signed PING (the panel answers PONG)
and a request with a forged signature (the panel must answer 401). Admin →
Discord shows the *last valid request* and the *last refused request* with the
reason:

| What Admin → Discord shows | Cause and fix |
|---|---|
| No valid and no refused request | Discord does not reach the panel: the URL must be the public **https://** address with a valid certificate (`APP_URL`), port 443 open, no IP filter, Basic-Auth or bot protection (e.g. a Cloudflare challenge) in front of `/discord/interactions`, and the deployed version must contain the endpoint. |
| Refused: *no public key saved* | Save the public key in Admin → Settings → Discord → *Bot & commands*. |
| Refused: *signature does not match the public key* (and no valid request) | The public key belongs to another application, or a proxy changes the request body. Copy the key again from *General information* of this application. One refused request per save is normal – it is Discord's forged test. |
| Refused: *timestamp outside the allowed window* | The server clock is wrong; enable NTP. |
| Valid request listed, Discord still refuses | A proxy or CDN changes the answer (status code or body); exclude `/discord/interactions` from caching and rewriting. |

Before this fix the endpoint answered 404 while *Answer slash commands* was
off, answered 503 in maintenance mode, and could answer 429 instead of 401
after many forged requests from the same network – each of which made the
check fail.

## Commands

| Command (de) | Who | What |
| --- | --- | --- |
| `/help` (`/hilfe`) | everyone | The bot's commands in the member's language. |
| `/link` (`/verknuepfen`) | everyone | Whether the Discord account is linked, with a link to the customer area. |
| `/account` (`/konto`) | linked customers | Active and suspended services, credit, open invoices, open tickets. |
| `/services` (`/dienste`) | linked customers | Up to 15 services with status and due date. |
| `/invoices` (`/rechnungen`) | linked customers | Up to 10 open invoices, overdue ones marked. |
| `/giveaway` (`/gewinnspiel`) | linked staff with `discord.manage` | Start, end and reroll giveaways (see [Giveaways](#giveaways)). |

Discord shows the German names to members with a German client.

## Giveaways

Admin → Discord → **Giveaways** (permission `discord.manage`) and the slash
command `/giveaway` (`/gewinnspiel`) use the same code
(`Nebrix\Discord\Giveaways\GiveawayService`); every change is in the audit
log (`discord.giveaway_*`).

| Step | What happens |
| --- | --- |
| **Create** | Prize, optional title and description, channel ID, 1–20 winners, end (at most 30 days after the start), optional later start, requirement. A giveaway with a later start is *scheduled* and posted when it starts (scheduler). |
| **Message** | Kind `giveaway` in the channel: prize, description, end (`<t:…:R>`, shown in each reader's time zone), entries, number of winners, requirement and the buttons **Enter** / **Leave the giveaway**. Texts in the shop's default language. |
| **Enter / leave** | Answers are only visible to the member: joined, already joined, withdrawn, requirement not met (with a hint, e.g. the link to the account link), ended. At most 20 clicks per member and minute. |
| **Entry counter** | The message is edited at most every 30 seconds while members click; the scheduler task catches up. |
| **Draw** | Scheduler task `discord.giveaways` (every minute). The giveaway changes from *running* to *ended* with a conditional update – only the run that wins this change draws, so a giveaway is drawn exactly once even if two scheduler runs overlap. Winners are drawn with `random_int()` (partial Fisher–Yates shuffle), without duplicates, from the entries only. "Linked account" and "active service" are checked **again** at the draw (unlinked or blocked accounts, no active service any more: not drawn). The message then shows the winners without buttons, and a separate announcement mentions exactly the winners (`allowed_mentions.users`) – nobody else is pinged. |
| **Reroll** | Only ended giveaways. Replaces one winner (marked *replaced*) or – without a winner – draws one more, always from the entries that have not won yet; the new winner is announced the same way. |
| **End now / cancel** | *End now* draws immediately. *Cancel* ends a scheduled or running giveaway without winners; the message says that it was cancelled. Ended giveaways cannot be changed any more. |

Requirements: **none**; **linked customer account** (`nx_discord_links`, active
account); **customer with an active service**; **Discord role** (checked with the
member's roles of the signed interaction when entering – not again at the draw,
because the bot does not look up members then).

`/giveaway start prize:… duration:1d 2h [winners] [channel] [requirement] [role] [description]`,
`/giveaway end id:…`, `/giveaway reroll id:… [user]`. Durations: `30m`, `2h`,
`1d 12h`, `1w`. Only a **linked staff account with the panel permission
`discord.manage`** may use it; the command is registered with
`default_member_permissions = Manage Server` so Discord hides it from other
members, but that is only a hint – the bot checks the panel permission on
every use. The command is offered when *Giveaways: offer the /giveaway command
to staff* is on (Admin → Settings → Discord → *Giveaways & role panels*).

## Role panels

Admin → Discord → **Role panels** (permission `discord.manage`): a message
(kind `role_panel`) in which members pick roles themselves.

| Mode | How members pick | Notes |
| --- | --- | --- |
| **Buttons** | One button per role (`rolepanel:<panel>:<role>`); a click gives the role or takes it back. | Up to 25 roles. |
| **Select menu** | One menu (`rolepanel:<panel>`); the selection becomes the member's roles **of this panel** – other roles are never touched. | "Most roles at once" limits the selection. |
| **Reactions** | The bot adds the configured emojis to its message; reacting gives the role, removing the reaction takes it back. | Needs the gateway connection (intent *Guild message reactions*). Up to 20 roles, one distinct emoji each. |

*Only one role of this panel at a time* (unique mode) removes the panel's other
roles when a member picks one (select menu: one choice).

**Safety.** The bot only hands out a role that

1. is configured on that panel – checked in the database on every click,
   selection and reaction; a role ID in a custom ID or selection that is not on
   the panel is refused,
2. exists on the server, is not `@everyone` and not managed by an integration
   or bot (booster, bot roles),
3. is **below the bot's highest role**, and
4. has **none** of the permissions Administrator, Manage Server, Manage Roles,
   Manage Channels, Manage Messages, Manage Webhooks, Ban, Kick, Mention
   Everyone, Moderate Members.

Points 2–4 are checked with fresh data from Discord (`GET /guilds/{id}/roles`
and the bot's own member roles) when a panel is saved – otherwise the panel is
not saved; if Discord cannot be reached, saving is refused. The form offers the
server's roles as a list (unsafe ones disabled) or, when Discord cannot be
reached, a role ID field. On clicks and reactions the result is cached for five
minutes (`nx_discord_role_checks`); after that, or after a failed role change,
it is checked again. A role that became unsafe in the meantime is not handed
out (and not taken away).

**Rate limits.** Each member can change roles *n* times per minute (setting,
default 10). Discord rate limits on clicks queue the change (`discord.role_panel`
job) and it is applied after the time Discord asks for; reaction changes always
run in the job queue and are retried the same way.

**Reactions in detail.** The gateway handler maps the message to the panel
through the bot's own messages (`nx_discord_messages`) and the emoji to the role
(unicode emojis with or without variation selector, server emojis by ID).
Reactions by bots and by the bot itself, reactions of other servers and on
other messages are ignored. An emoji that is not on the panel is removed again
(best effort: needs *Manage Messages* in the channel; without it the reaction
simply stays and nothing else happens). In unique mode the other panel roles
are removed, but the member's other reactions stay on the message.

Saving a posted panel updates its message in place; *Delete* removes the panel
and its message. Roles members already have stay.

## Operations

- `bin/nebrix discord:commands` registers the commands from the command line.
- `bin/nebrix discord:gateway` runs the gateway connection in the foreground
  (stops cleanly on SIGTERM/SIGINT).
- Old interaction IDs (replay protection) are removed daily by the scheduler
  task `discord.prune_interactions`.
- Failed deliveries (missing access, unknown channel) are listed in
  Admin → Discord with Discord's error message; they are not retried until the
  content changes again. Deliveries that failed for temporary reasons (Discord
  unreachable, server errors) after all attempts are queued again by the
  scheduler task `discord.retry_messages` (every 15 minutes, for two days).
- Switching the gateway off, or changing the bot token, the server or the
  message content setting, ends the gateway connection within a minute.

## Tickets

Customers open and answer support tickets on the Discord server. The ticket
is an ordinary panel ticket (single source of truth): staff work in the admin
area as usual, Discord only shows the conversation in a **private thread**
that only the customer, the support role and the bot see.

### Set-up

1. Admin → Settings → Discord → *Tickets in Discord*: switch it on, enter the
   **channel of the ticket panel**, optionally a separate **text channel for the
   threads** (empty = the panel channel), a **support role** and a **log channel**
   (channel and role IDs: Discord developer mode → right-click → *Copy ID*).
   Support tickets must be switched on in the panel (Settings → System).
2. The bot needs in the thread channel: *View Channel*, *Send Messages*,
   *Create Private Threads*, *Send Messages in Threads*, *Manage Threads*,
   *Embed Links*, *Add Reactions*, *Read Message History* (all part of the
   invite link in Admin → Discord).
3. Admin → Discord → **Tickets in Discord** → *Post the panel*. The panel is a
   bot message (kind `ticket_panel`) with the button **Open a ticket**
   (`Ticket erstellen` on German servers – texts in channels use the default
   language of the shop). Posting again edits it; after changing the channel
   it is removed from the old one. *Remove the panel* deletes it (existing
   threads stay).
4. Optional: switch on *Read message texts in ticket threads* (Bot & commands)
   together with the **Message Content Intent** in the developer portal and
   run the gateway, so customers can simply write in the thread.

### Flow

| Step | What happens |
| --- | --- |
| **Open a ticket** (button) | Unlinked members get the hint to link their account (Account → Communication). Linked customers get a form: subject (3–120 characters) and message (10–2,000 characters). No service or priority (Discord forms have no select menus); tickets get priority *normal*. |
| Form sent | The panel ticket is created at once (first message with source `discord`) and the member gets a private answer with the ticket number and a link to the customer area. The flood limit of the web form applies (`ticket-create:<user>`, 5 per hour). The queue job `discord.ticket` then creates the private thread `ticket-<number>` (type 12, not invitable, archived after 7 days without activity), adds the member, posts the first message (subject, message, buttons **Reply** / **Close**, link to the customer area; mentions only the member and the support role) and updates the private answer with a link to the thread. |
| **Reply** (button) | Form with the answer (2–2,000 characters). The ticket owner answers as customer (`ticket-reply:<user>`, 30 per hour, same as the web), linked staff with the panel permission `tickets.reply` answer as staff (audit log `ticket.replied`, the customer gets the usual e-mail). Everybody else gets a private refusal. The answer is added like a web reply (status, reopening a closed ticket) and shown in the thread. |
| Message in the thread | Only with message content switched on (gateway event `MESSAGE_CREATE`, intent *Guild Messages*): messages of the ticket owner become customer replies, messages of linked staff with `tickets.reply` staff replies. Bots (the bot itself), webhooks, system messages and all other members are ignored; a message is added once even if Discord delivers it twice. The bot confirms with ✅. Too long (over 4,000 characters), rate limited or ticket closed: not added, the bot answers in the thread. **Attachments are not downloaded**: their Discord links are added to the message as text lines (only `cdn.discordapp.com` / `media.discordapp.net`); Discord links expire after about a day, so ask for important files in the customer area. |
| Answer in the panel | Staff answers (admin area, admin API) appear in the thread as the **support team** (`<brand> Support`, like in the customer area – never the staff member's name). Customer replies on the web or by e-mail appear as well, marked with their source. The hook is in `TicketNotifier::staffReplied()` / `closed()`; the e-mails are unchanged. Only the ticket's own messages are ever sent (the panel has no internal notes; assignment and priority are never posted). |
| **Close** (button) | Asks for confirmation. The ticket owner or linked staff with `tickets.manage` close the ticket in the panel (staff: audit log and the usual *ticket closed* e-mail). The thread gets a closing note, its first message loses the buttons, then it is archived and locked. |
| Closed / reopened in the panel | Closing in the admin area archives and locks the thread; an answer to a closed ticket reopens the ticket and unlocks the thread. Changes without an immediate trigger (customer closes or answers on the web, by e-mail or API, status changed in the admin area) are picked up by the scheduler task `discord.ticket_threads` (every 5 minutes). |

The log channel (optional) gets one line when a ticket is opened in Discord or
closed: ticket number, subject (escaped) and a link to the admin area – never
message texts.

### Security

- Who may act is decided by the panel only: the confirmed account link
  (`nx_discord_links`) and the panel permissions of linked staff accounts.
  The support role and Discord permissions never authorize anything.
- Ticket IDs in buttons are checked against the database and the acting user
  on every click and form.
- User texts are escaped Markdown in embeds; mentions are never resolved
  except the member and the support role in the first thread message.
- The token of the "open a ticket" interaction (valid 15 minutes) is kept in
  `nx_discord_ticket_threads.interaction_token` only until the job has updated
  the member's answer; the scheduler task removes tokens older than 15 minutes.

### Failures

- Discord calls run in the queue: rate limits are retried, refusals (missing
  access, unknown channel) are not. When the thread cannot be created, the
  member's private answer says so and links to the ticket in the customer
  area; Admin → Discord → Tickets lists it with Discord's error message, and
  the error is logged. The ticket itself always exists.
- Messages in threads are bot messages of `nx_discord_messages` (kinds
  `ticket_thread`, `ticket_message`, `ticket_event`, `ticket_notice`,
  `ticket_log`) and show up in Admin → Discord like all others.

### Data

- `nx_discord_ticket_threads`: ticket ↔ thread (unique both ways), parent
  channel, member, state (`pending`, `open`, `failed`), last error, last
  mirrored message, `closed_at` (thread archived).
- `nx_discord_ticket_inbound`: Discord messages added to a ticket through the
  gateway (added once, never echoed back).
- `nx_ticket_messages.source` has the new value `discord`.

## Announcements: blog, changelog and manual posts

Settings: Admin → Settings → Discord → *Announcements* (group
`discord_announce`). Per kind a switch, a channel ID and optionally one role
ID to mention. A message mentions at most that role: `allowed_mentions` lists
exactly this role (`parse` stays empty), the `@everyone` role (ID = server ID)
is refused. The role must be mentionable, or the bot needs the "Mention
Everyone" permission (which then still only reaches the listed role).

| Kind (`nx_discord_messages.kind`) | Source | Posted | Edited | Removed |
| --- | --- | --- | --- | --- |
| `blog` (ref = post ID) | Marketing → Blog | when the post becomes public (on save, scheduled posts by the scheduler) | on every change of title, teaser, cover, … | set back to draft, deleted |
| `changelog` (ref = entry ID) | Marketing → Changelog | when the entry becomes public | on every change | set back to draft, deleted |
| `announcement` (ref = ID) | Admin → Discord → Announcements | on "Post to Discord" | on save | on delete |

- **Embeds**: title (Markdown escaped), link to the public page
  (`/blog/<slug>`, `/changelog#entry-<id>` while the changelog page is
  switched on), a plain-text excerpt of at most 300 characters, author and
  cover image (blog, the cover is public together with the post),
  category and version (changelog), brand colour, publication time.
- **Hooks and catch-up**: the blog and changelog admin controllers update
  Discord right after saving or deleting (`NewsAnnouncer::sync…Safely()`: a
  failure is logged and never breaks saving). The scheduler task
  `discord.news` (every 5 minutes) posts scheduled entries once they are due
  and re-checks every record that has a message; unchanged messages are not
  sent again. Blog posts are only posted when the blog is shown on the
  website.
- **No flood**: only records published within the last 7 days are posted for
  the first time, so switching the feature on does not post the whole
  archive.
- **Channel changed**: the next change posts the message in the new channel
  and deletes the copy in the old one.
- **Manual announcements** (`discord.manage`, table `nx_discord_announcements`):
  channel (one of the configured channels or any channel ID), title, text up
  to 4000 characters, optional colour and role. "Preview" renders the
  announcement without storing or sending anything. The text is Discord
  Markdown written for Discord, so it is **not** escaped – but it can still
  ping nobody except the chosen role. Posting, editing and deleting are
  audit-logged (`discord.announcement_*`); the list shows whether Discord
  accepted the message.

## Changelog

Marketing → Changelog (`content.view` to look, `content.manage` to change,
like the blog; audit actions `changelog.created|updated|deleted`). An entry has
a title, an optional version, a category (new, improved, fixed, security), a
Markdown text (rendered with the safe renderer of the blog, HTML is shown as
text), a status (draft/published) and a publication date – a date in the
future schedules it. The public page `/changelog` (switch and page size in
Settings → Marketing → *Changelog*, link in the website footer) lists
published entries whose date has been reached, newest first, with
pagination; each entry has the anchor `#entry-<id>`.

`/changelog` in Discord (everyone, answer only visible to the member) shows
the latest five public entries with a link to the page. The command is
offered while the changelog page or the Discord posting is switched on.

## Status in Discord

Settings: Admin → Settings → Discord → *Status in Discord* (group
`discord_status`): switch, status channel, optional role for new incidents,
and whether the bot status shows the status page.

- **Status board** (kind `status_board`, ref `board`): overall state, the
  visible components grouped like the public status page (🟢 operational,
  🔧 maintenance, 🟡 degraded, 🟠 partial outage, 🔴 major outage), current
  incidents, upcoming maintenance, a link to `/status` and "last updated"
  (`<t:…:R>`). "Last updated" is the time the content last changed, so the
  scheduler task `discord.status` (every minute) and the hooks in
  Admin → Status page only edit the message when something really changed.
- **Incidents and maintenance** (kind `status_incident`, ref = incident ID):
  one message per published entry with the latest update, status, impact,
  affected (visible) components and time; edited with every update. A
  resolved or completed entry keeps its message (✅). Unpublishing or
  deleting an entry removes it. New incidents mention the configured role
  (maintenance does not). Entries already resolved before the feature was
  switched on are not posted.
- **Bot status** (`StatusPresence`): "All systems operational" (online),
  "1 incident" / ":n incidents" (idle, *do not disturb* for partial or major
  outages), "Maintenance in progress" (idle), in the language of the channel
  messages. A fixed *Bot status text* takes precedence; off with the
  *Show the state of the status page as bot status* switch.
- `/status` (everyone, answer only visible to the member): overall state,
  components that are not operational, current incidents and upcoming
  maintenance, with a button to the status page.

All texts come from `StatusService::overview()`, i.e. only published entries
and visible components – exactly what the public status page shows.

### Unlinked accounts

When the Discord account of a ticket owner is unlinked, linked to another
customer or the customer account is blocked, the thread is no longer updated
(state `unlinked`) and the old Discord account is removed from it – checked
before every update and by the scheduler task `discord.ticket_threads`. The
ticket itself continues in the customer area.
