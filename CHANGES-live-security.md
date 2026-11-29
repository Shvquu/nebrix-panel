# Live area – security review fixes

Findings of the independent security review of the live status, the game
server console and the Web Vitals beacon. Details in
`DOCUMENTATION/LIVE_AND_GAMES.md` and `DOCUMENTATION/PERFORMANCE.md`.

## Live status streams: worker exhaustion (MEDIUM)

* **User-visible:** a reload or quick navigation in the same tab gets its live stream after about 6 s (the page is rendered fresh; `live.js` retries the stream once, then polls). Pages over a limit poll the status as before.
* Stream starts (connects, reconnects, reloads) are rate-limited per user and minute (`max(10, live.max_streams_per_user × (⌈60 / live.stream_seconds⌉ + 1))`, 16 with the defaults) and five times that per client network (IPv4 address / IPv6 /64).
* A newer stream of a tab takes the slot over only when the slot is at least 5 s old (before: always, so a loop of requests for one tab held ever more PHP workers).
* Open streams in total are capped (unexpired slots of all users).
* Refused streams answer `429` with `Retry-After` and hold no worker.
* The slot bookkeeping no longer locks the user's row in `nx_users` (`SELECT … FOR UPDATE`); it uses a named lock per user (`GET_LOCK`, 1 s).
* **Migration** `2026_11_30_000124_add_live_stream_acquired_at`: `nx_live_streams.acquired_at` (DATETIME NULL; existing rows stay NULL = no restriction). Additive only.
* **Setting** `live.max_streams_total` (default 50, 1–10000): open live streams in total.

## Game server console: permissions re-checked while the relay runs (MEDIUM-LOW)

* **User-visible:** a team member whose access is revoked (or a suspended user, a suspended server, staff whose role lost `services.manage`) loses the open console at the next check: "Your access to this server console has ended." (no automatic reconnect). Withdrawn manage rights (membership reduced to view, owner's customer group without "may manage services") make the open console read-only with a notice. A game console session lasts at most 2 hours; the page reconnects by itself.
* Console sessions are bound to the user and the granted mode (customer/staff, log only/commands; `options.mode` in the encrypted session target). The console proxy re-checks the rights (`GameConsole::rights()`) before every command and power signal, before every Wings token refresh and at least every 2 minutes, also without traffic (`RelayFilter::tick()`, called by `WebSocketProxy` on every loop pass). Fails closed.
* No migration, no setting. The 2-hour limit is `GameConsole::MAX_LIFETIME_SECONDS`; `CONSOLE_MAX_LIFETIME` (4 h) still applies to all consoles.
* Tested against the fake Pterodactyl API and the fake Wings socket only.

## Game server console: admin-only Wings events (LOW)

* **User-visible:** customer consoles no longer show the installation log (`install output`) and show a generic message instead of the details of `daemon error` ("The game server reported an error. If this persists, please contact our support."). Staff consoles (admin service page) keep both.
* Wings sends these events because the client API key belongs to a root administrator. No migration, no setting. Tested against the fake Wings socket only.

## Web Vitals beacon `POST /rum`: fake measurements (LOW)

* An `Origin` header is now required and must match scheme, host and port of `APP_URL` or of the address the request was sent to (before: only checked when present, host only). Browsers send `Origin` with every POST, also with same-origin `sendBeacon` (checked with Chromium against the demo).
* Page types of the administration (`/admin…`) are counted only from staff sessions; from customers and visitors they are dropped (204, not stored).
* Rate limits unchanged. No migration, no setting.
