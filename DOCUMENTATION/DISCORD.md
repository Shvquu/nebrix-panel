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
  content changes again.
