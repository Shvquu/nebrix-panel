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
