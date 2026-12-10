# MCP server for AI assistants

Nebrix offers its REST API to AI assistants (Claude Code, Codex, Cursor,
VS Code and every other client of the **Model Context Protocol**) as MCP
tools. A customer – or a staff member – connects the assistant with an API
token and can then ask it, for example, "Which of my servers are due next
month?" or "Open a ticket about the slow game server".

## Enabling

Admin → Settings → System → *REST API*:

1. *Enable the REST API* (`api.enabled`) – required.
2. *Enable the MCP server for AI assistants* (`api.mcp_enabled`, off by
   default).

With either switched off, `/mcp/*` answers `404`.

## Endpoints

| Endpoint | Tools |
|---|---|
| `POST /mcp/read` | read-only tools (`get_*`, `list_*`) |
| `POST /mcp/write` | all tools, including those that change data (orders, payments, cancellations, tickets …) |

Transport: *Streamable HTTP*, answered with plain JSON (no server-sent
events; `GET` answers `405`). Protocol versions 2025-06-18, 2025-03-26 and
2024-11-05. Supported methods: `initialize`, `ping`, `tools/list`,
`tools/call` (plus empty `resources/list`, `resources/templates/list`,
`prompts/list`); notifications and client answers are acknowledged with
`202`.

Authentication: the API token in the `Authorization: Bearer nbx_…` header,
exactly as for the REST API (scopes, IP allowlist, expiry, rate limit,
maintenance mode, suspended accounts). Requests carrying an `Origin` header
of another host than `APP_URL` are refused (`403`, DNS rebinding
protection).

## Tools

There is one tool per REST endpoint (`src/Mcp/McpTools.php`, generated from
the endpoint table of `Nebrix\Api\OpenApi`, a test keeps both in sync).
`tools/list` only lists the tools the token may use: its scopes and, for
admin scopes, the staff permissions of its owner. Not offered: the PDF and
XRechnung downloads and **the access data of services**
(`services:credentials`) – passwords would end up at the AI provider.

A tool call is executed as an internal request to its REST endpoint with
the same token. Validation, data isolation, limits and the audit log
therefore behave exactly as with the REST API; audit entries carry
`"via": "mcp"`. Every tool call counts against the API rate limit
(`api.rate_limit`) in addition to the MCP request itself.

Errors of the endpoint are returned as tool results with `isError: true`
and the API error (`{"status": 404, "error": {...}}`); invalid arguments,
unknown tools and missing scopes are JSON-RPC errors (`-32602`).

## Confirmation of write tools

Tools that change data never act on their first call:

1. The first call returns a summary – action, request, arguments, whether it
   costs money and, where useful, the current state (the product to be
   ordered, the invoice to be paid, the service to be cancelled …) – and a
   `confirmationToken`.
2. The assistant shows the summary to the user. Only after the user agreed
   it repeats the call with **the same arguments** plus the
   `confirmationToken`.

The confirmation token is signed with the application key
(`Nebrix\Mcp\Confirmations`), bound to the API token, the tool and a hash of
the arguments, and valid for 10 minutes. It doubles as the
`Idempotency-Key` of the REST request: repeating a confirmed call replays the
stored answer instead of ordering or paying twice.

## Connecting a client

Store the token in an environment variable (never in a file of a
repository):

```bash
export NEBRIX_API_KEY="nbx_…"
```

Claude Code:

```bash
claude mcp add --transport http nebrix https://panel.example.com/mcp/read --header 'Authorization: Bearer ${NEBRIX_API_KEY}'
```

Further clients (Codex, Cursor, VS Code, generic JSON configuration) are
described on the developer page `/developers#ai` of the installation.

## Security notes for users

* Create a separate token for the assistant with only the scopes it needs
  and a short lifetime; prefer `/mcp/read`.
* The token has the rights of its scopes; write tools can cost money
  (orders, payments, package changes).
* Assistants make mistakes – read the confirmation summary before agreeing.
* Data returned by the tools is sent to the provider of the AI model.

## Test status

* Automated tests: `tests/Feature/McpTest.php` (protocol, tool lists per
  endpoint/scope/permission, read calls, confirmation flow, replay, expiry,
  origin and switch checks).
* Interoperability: checked against a local installation with the official
  MCP Inspector in CLI mode (version 0.17.2, Streamable HTTP):
  `initialize`, `tools/list`, a read tool, and a write tool with
  confirmation, execution and refusal of changed arguments.
* Claude Code 2.1.341: connected with exactly the command shown on the
  developer page (`claude mcp add --transport http … --header
  "Authorization: Bearer ${NEBRIX_API_KEY}"`); `claude mcp list` reports
  the server as connected, a read tool (`get_account`) returned the account
  data, and with `/mcp/write` Claude showed the confirmation summary of
  `open_ticket`, asked the user and created the ticket only after the user
  agreed.
* The configurations for Codex, Cursor and VS Code follow the documentation
  of those clients; they have not been tested with the clients themselves.
