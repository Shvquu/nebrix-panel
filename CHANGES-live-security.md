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
