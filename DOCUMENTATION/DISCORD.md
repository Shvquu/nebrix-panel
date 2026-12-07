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
  Admin role by the migration).

## Set-up

1. **Developer portal** (https://discord.com/developers/applications), the same
   application as for the account link:
   - *Bot*: copy the token into Admin → Settings → Discord → *Account link & roles* (bot token).
   - *General information*: copy the **Public key** into *Bot & commands*.
   - *General information*: set **Interactions endpoint URL** to the URL shown
     in Admin → Discord (`<APP_URL>/discord/interactions`). Discord checks the
     endpoint when you save, so switch on *Answer slash commands, buttons and
     forms* and save the public key first.
   - *Bot → Privileged gateway intents*: switch on **Message Content Intent**
     only if you want ticket thread messages to be read (see the ticket
     section); then switch on the matching setting too.
2. **Add the bot to the server** with the link in Admin → Discord (scopes
   `bot applications.commands`, with the permissions the features need). Move
   the bot's role above the roles it should hand out.
3. **Register the commands**: Admin → Discord → *Register commands* (again after
   switching features on or off, and after updates).
4. **Gateway**: switch on *Run the gateway connection* and start the
   `discord` service (`docker compose up -d discord`). Admin → Discord shows the
   connection state, the bot user and the last heartbeat. If Discord refuses the
   token or the intents, the worker waits until the settings change.

## Commands

| Command (de) | Who | What |
| --- | --- | --- |
| `/help` (`/hilfe`) | everyone | The bot's commands in the member's language. |
| `/link` (`/verknuepfen`) | everyone | Whether the Discord account is linked, with a link to the customer area. |
| `/account` (`/konto`) | linked customers | Active and suspended services, credit, open invoices, open tickets. |
| `/services` (`/dienste`) | linked customers | Up to 15 services with status and due date. |
| `/invoices` (`/rechnungen`) | linked customers | Up to 10 open invoices, overdue ones marked. |

Discord shows the German names to members with a German client.

## Operations

- `bin/nebrix discord:commands` registers the commands from the command line.
- `bin/nebrix discord:gateway` runs the gateway connection in the foreground
  (stops cleanly on SIGTERM/SIGINT).
- Old interaction IDs (replay protection) are removed daily by the scheduler
  task `discord.prune_interactions`.
- Failed deliveries (missing access, unknown channel) are listed in
  Admin → Discord with Discord's error message; they are not retried until the
  content changes again.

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
