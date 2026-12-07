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
