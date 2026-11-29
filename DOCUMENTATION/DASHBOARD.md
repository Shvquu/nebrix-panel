# Customer dashboard and service list

This document describes the customer start page (`/dashboard`), the service
list (`/services`) and the invoice overview (`/invoices`) features of the
dashboard area. Code: `src/Dashboard/`, `src/Controller/Customer/DashboardController.php`,
`src/Controller/Customer/ServiceCardController.php`, templates
`resources/views/customer/dashboard.twig`, `resources/views/customer/services/index.twig`
(+ `_card.twig`, `_table.twig`, `_macros.twig`), `resources/views/customer/invoices/index.twig`,
assets `public/assets/css/dashboard.css` and `public/assets/js/dashboard/*.js`
(loaded by these pages only).

## Service cards

The service list and the "Services" section of the dashboard show one card per
service (`Nebrix\Dashboard\ServiceCards`). All values come from the database –
rendering the list never contacts a remote system.

| Kind | Picture | Facts with copy button |
|---|---|---|
| Game server | cover image of the game (`/media/games/{image}`, active games only) | address `IP:Port` (primary allocation stored with the service) |
| VPS / LXC / dedicated | operating system logo (simplified monochrome inline SVG) | IPv4, IPv6, hostname, SSH command (`ssh <user>@<IPv4>`; not for Windows) |
| TeamSpeak | category icon | `voice host:port` |
| Domain | category icon | domain name, expiry date (end of the paid term or the scheduled cancellation date) with "in N days" (highlighted from 30 days) |

* **Operating system**: detected (`Nebrix\Dashboard\OsLogo`) from the name of the
  server template of the service (`remote.template_id`), the label of the image in
  the product's reinstall list, the image (`remote.template`) or the LXC
  `ostemplate`. Known: Debian, Ubuntu, Rocky Linux, AlmaLinux, CentOS, Fedora,
  openSUSE, Arch Linux, Alpine Linux, FreeBSD, Windows; others get a generic
  server icon. The marks are simplified shapes, not the official logos.
* **SSH user**: the cloud-init user of the KVM template, otherwise `root`.
* Addresses are only shown while the service is active or suspended.
* Every card shows status, next due date and the net recurring price.
* **Copy buttons** use the Clipboard API (fallback: a temporary text field and
  `execCommand('copy')`); success is shown with a check mark and announced in a
  `role="status"` live region; failures tell the customer to copy manually.
* **Card/table toggle** on the service list: the choice is remembered per browser
  in `localStorage` (`nx.services.view`, wrapped in `try/catch` – without storage
  the list simply starts with the cards). Without JavaScript the cards are shown
  and the toggle is hidden.
* Services shared through team access are listed under "Shared with me" with the
  owner's name, with the same cards.
