# RiskyBuyer – Customer Flags for WooCommerce

WordPress/WooCommerce plugin that maintains a list of **problematic clients**
(by phone and/or name, with a reason and note) and automatically flags their
orders in the admin. Built on a **storage-provider** abstraction so the list
can optionally sync with a **shared central service** (riskybuyer.com) used by
many sites.

Interface language: Bulgarian (the shop's audience).

## Status

`v1.0.2`. The list is stored locally; central sync is optional (Settings tab).
Releases are currently uploaded to the site **manually** (see Deploy). Not yet
published in the WordPress.org directory.

## Features

- Blacklist clients by **phone or name** + reason (`uncollected` / `fake` /
  `abusive` / `other`) + free note.
- Orders of blacklisted clients are flagged in the orders list (warning badge +
  colored bar) — works **across pagination** (computed server-side).
- Order edit screen: a warning banner + panel when the client is blacklisted;
  otherwise a single **"Mark as problematic"** button that reveals the
  reason/note form on click.
- Admin page **"Проблемни клиенти"** with tabs:
  - **Списък** — search/filter; edit/delete (admins only); autocomplete of
    customers from existing orders.
  - **Добавяне** — add one client, or **bulk** (one per line, batch reason/note;
    existing entries skipped).
  - **Настройки** — optional central sync: server URL + API key (validate-once),
    manual sync/push.

## Permissions

| Action | Capability |
|--------|------------|
| Add | `edit_shop_orders` |
| Edit / delete / manage | `manage_options` |

## Structure

```
riskybuyer.php                               Bootstrap, constants, activation hook
includes/
  class-riskybuyer-plugin.php                Wiring + shared admin assets
  class-riskybuyer-blacklist.php             Service: normalize, perms, CRUD, matching, reasons
  class-riskybuyer-orders.php                Order queries for both storages (HPOS, posts)
  class-riskybuyer-matcher.php               Match current-view orders -> map
  class-riskybuyer-ajax.php                  AJAX: mark / unmark, settings, sync, search
  class-riskybuyer-settings.php              Settings storage
  class-riskybuyer-remote-sync.php           Optional sync with the central service
  storage/
    interface-riskybuyer-storage-provider.php  Storage contract
    class-riskybuyer-local-table-provider.php   Local DB table implementation
  admin/
    class-riskybuyer-orders-list.php         Orders list flagging
    class-riskybuyer-order-metabox.php       Order edit panel + mark form
    class-riskybuyer-admin-page.php          Management page: menu, tabs, form actions
    class-riskybuyer-{list,add,settings}-tab.php   What each tab shows
assets/admin.css, assets/admin.js
languages/                                   .pot + bg_BG .po/.mo
server/                                      Central FastAPI service (separate deploy)
docs/PLAN.md, docs/CENTRAL-SYNC-PLAN.md      Plans & specs
```

## Install (manual)

1. Copy the plugin folder to `wp-content/plugins/riskybuyer/` on the site.
2. Activate **RiskyBuyer** in WP Admin → Plugins (creates the DB tables).
   - Tables are also created/upgraded on demand on any admin request.
3. Manage the list under **WP Admin → Проблемни клиенти**.

Requires WooCommerce. Works with HPOS (the new `wc-orders` screen) and the
legacy orders screen.

## Tests

`bin/test` runs everything; CI runs it on every pull request.

- `bin/test unit`: the normalization rules, plain PHP.
- `bin/test server`: the central API, pytest.
- `bin/test integration [name]`: the plugin in a throwaway WooCommerce (Docker), once per order
  storage. Each test in `tests/integration/` starts from a clean shop and never reaches the network.

## Build & deploy

- **Build the distributable zip** (`riskybuyer.zip`, gitignored) from a clean
  copy of the plugin files minus the `.distignore` exclusions
  (`server/`, `docs/`, `tests/`, `bin/`, `README.md`, dotfiles), packed under a
  top-level `riskybuyer/` folder.
- **Release:** bump the version in `riskybuyer.php` (header `Version:` and the
  `RISKYBUYER_VERSION` constant) and `readme.txt` (`Stable tag` + a `Changelog`
  entry), then rebuild the zip.
- **Deploy to the live site:** the slug/folder and main file became `riskybuyer`
  in v1.0.2 (previously `risky-buyer`). On the existing install this is a one-time
  migration: rsync the built plugin into `wp-content/plugins/riskybuyer/`, remove
  the old `wp-content/plugins/risky-buyer/` folder, restore ownership, and
  re-activate the plugin once (the main-file rename deactivates the old copy).
  From v1.0.2 on the folder name and main file are stable again. The central
  FastAPI service under `server/` is deployed separately — see `server/README.md`.

## Central sync

`Riskybuyer_Remote_Sync` talks to the central service (riskybuyer.com) so
multiple sites can share one list: reading needs an API key, writing a key with
write scope (`Authorization: Bearer <key>`, scoped per domain). See `docs/CENTRAL-SYNC-PLAN.md`
and `server/README.md`.
