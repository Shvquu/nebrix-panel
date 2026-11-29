# Interface frame (customer and admin areas)

This document describes the parts of the interface that are shared by every page of the customer area (`layouts/customer.twig`) and the administration (`layouts/admin.twig`): the command palette, navigation enhancements, toasts, the notification center, the mobile bottom navigation, micro-animations and empty states.

Everything is server-rendered; the JavaScript in `public/assets/js/shell/` only enhances the pages (no framework, no CDN, no inline scripts or styles – the strict Content Security Policy stays unchanged unless noted). All features respect `prefers-reduced-motion`, keep the keyboard focus visible and work without JavaScript in a reduced form.

## Command palette (Ctrl+K / Cmd+K)

Opens with **Ctrl+K** (Windows/Linux) or **Cmd+K** (macOS), with **/** when no input field has the focus, by clicking or typing into the search field of the top bar, or with the search button (staff without the customer search). One field searches:

| Area | Source | Groups |
|---|---|---|
| Both | side menu (rendered by the server, so only permitted entries) | Pages |
| Customer | commands in `layouts/customer.twig` | New ticket (when tickets are enabled), Top up credit, Restart server, Pay open invoices, Order a new service, Change password, Toggle dark mode |
| Admin | commands in `layouts/admin.twig` | Create customer (`customers.manage`), Create product (`products.manage`), Open the customer area, Open the status page, Toggle dark mode |
| Customer | `GET /search?q=…` | Services, Domains, Invoices, Support tickets, Orders |
| Admin | `GET /admin/search?q=…` | Customers, Services, Domains, Invoices, Orders, Support tickets |

Keyboard: **↑/↓** move, **Enter** opens (Ctrl/Cmd+Enter in a new tab), **Esc** closes (in "choose a server" it first returns to the search). The palette is a modal `<dialog>` (focus stays inside, the background is inert), the field is an ARIA combobox with `aria-activedescendant`, results are a listbox with labelled groups, and the number of results is announced through a polite live region.

**Restart server** switches the palette to "choose a server": it lists the active servers (VPS, LXC, dedicated, game and TeamSpeak servers) the user may manage – own ones and those shared with the team permission *services.manage* – and opens the service page at `#service-actions`, where the management card is scrolled into view and its first action button gets the focus. The restart itself is still a normal POST with CSRF token and confirmation on the service page.

**Recently opened** lists the last six results the user opened (title, subtitle, link) in the browser's `localStorage`, under a key per user ID. It is cleared when the user signs out through the menu. Nothing of it is sent to the server.

Without JavaScript the top-bar field keeps working as before (product search in the customer area, customer search in the administration).

### Search endpoints

`GET /search` (signed-in, verified customers) and `GET /admin/search` (staff with `admin.access`) return JSON:

```json
{"query": "web", "groups": [{"key": "services", "label": "Dienste", "items": [{"title": "web-01", "subtitle": "VPS / KVM-Server · aktiv", "href": "/services/12", "icon": "services"}]}]}
```

* Queries shorter than two characters return no groups; longer ones are cut to 100 characters. The browser waits 180 ms after the last key press (debounce) and cancels outdated requests.
* At most 60 searches per user and minute (`429` with `Retry-After`), at most 8 results per group.
* Every result is authorised on the server:
  * **Customers** find their own services, domains (services of the category *domain*), invoices, tickets and orders, plus the services shared with them through team access with *services.view* (all or the selected services, active memberships of active accounts only – `TeamService::memberships()`) and the invoices of accounts that granted *billing*. Tickets and orders are never shared.
  * **Staff** only get the groups their role allows: customers (`customers.view`; customer accounts only, no staff accounts), services and domains (`services.view`), invoices (`invoices.view`), orders (`orders.view`), tickets (`tickets.view`). A role without any of these gets only the menu pages.
* Results contain plain text only and are rendered with `textContent`; links are always same-origin paths. Responses are `no-store`.
* Matching: customers – anywhere in service names, host names, IP addresses, invoice/order numbers and ticket subjects, within the account's own rows (small, index-scoped sets). Staff – **prefix** matches (`LIKE 'term%'`) on indexed columns, each as its own small lookup: e-mail, first name, last name, company, "first last" combinations, customer number (`123` or `#123`); service name, host name (`nx_services.search_host`), IP address (`nx_ip_addresses.address`), service ID; invoice and order numbers or IDs; ticket ID or subject.

Migration `2026_11_30_000100_add_search_indexes` adds the indexes `nx_users(last_name)`, `(first_name)`, `(company)`, `nx_services(name)`, `nx_ip_addresses(address)`, `nx_tickets(subject)` and the virtual generated column `nx_services.search_host` (host name or domain from the order options in `config._options`) with an index. The column is computed by the database, needs no backfill and is never written by the application.
