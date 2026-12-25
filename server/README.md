# RiskyBuyer server

Central shared-blacklist API + site for the Problem Client WooCommerce plugin.
Lightweight **FastAPI** app with **SQLite**, served behind the homelab
`nginx-proxy` for `riskybuyer.com`.

- Read: `GET /v1/entries?cursor=<n>`: 0 to start, then the `cursor` of the last answer, while `has_more`.
  Needs a valid key of any scope: the list holds names and phone numbers, so there is no open mode. Without a key it answers 401, with an unknown one 403.
  `?since=<ts>` is the older way, kept for plugins up to 1.0.3.
- Removal erases: a removed entry keeps only its id, source site, status and time, so that stores stop
  matching it. A later push of the same id does not bring it back. Entries removed earlier, or by hand in
  the database, are erased when the service starts.
- After the database goes back to a backup, stores read the list anew (a cursor this key was never given
  starts over) and, as at every sync, repeat all their own removals. Removals made by hand since that backup are repeated by hand.
- Limits: 500 entries and 1 MB per push; the appeal form is rate-limited per visitor. Past 200 appeals a
  day from everyone together the rest is stored as `held`, listed after the new ones.
  An answered appeal is erased by hand, see below.
- Authenticated write: `POST /v1/entries`, `DELETE /v1/entries/{uuid}` —
  requires `Authorization: Bearer <key>` whose scope is `write`. The server
  stamps `source_site` from the key, and updates/deletes only affect that
  owner's entries (so only authorized domains, e.g. dobavki.club, can write).
- Site: `/` (landing), `/terms`, `/privacy`.

## Layout
```
app/main.py        FastAPI app, DB, auth, endpoints, static
app/manage.py      CLI: create-key / list-keys / revoke-key / appeals / erase-appeals
app/static/        index.html, terms.html, privacy.html
deploy/risky-buyer.service  systemd unit (uvicorn on :8080)
deploy/nginx-riskybuyer.conf nginx-proxy vhost template
requirements.txt
tests/             pytest; `make check` in server/ runs it and pip-audit over constraints.txt
```

## Deploy (LXC container on the homelab)
`hl deploy risky-buyer` ships the code; `deploy/ct.sh` in the repository root does the rest. The gateway installs it
as `/usr/local/sbin/ct` for root only (interface: uscc-backup `docs/ct.md`): `ct deploy` installs packages, the user
and the directories, `ct update` the dependencies and restarts, `ct backup|restore|check` cover the nightly backup.

Once for a new container:
```bash
# 1) RB_PROXY=<reverse proxy address> into /etc/risky-buyer/risky-buyer.env (0600)
# 2) deploy/risky-buyer.service into /etc/systemd/system, then systemctl enable --now risky-buyer
# 3) on nginx-proxy: deploy/nginx-riskybuyer.conf (set __APP_IP__), certbot --nginx
```

## API keys
```bash
cd /opt/risky-buyer/server
/opt/risky-buyer/venv/bin/python -m app.manage create-key dobavki.club write
/opt/risky-buyer/venv/bin/python -m app.manage create-key example.com read --days 365   # reads only, for a year
/opt/risky-buyer/venv/bin/python -m app.manage list-keys             # id, site, scope, expiry, last day used
/opt/risky-buyer/venv/bin/python -m app.manage revoke-key <id>       # works at once
```

## Appeals
```bash
/opt/risky-buyer/venv/bin/python -m app.manage appeals
/opt/risky-buyer/venv/bin/python -m app.manage erase-appeals 12 15   # answered: name, phone and message are gone
/opt/risky-buyer/venv/bin/python -m app.manage erase-appeals --held  # everything kept aside in a flood
```

## Visitors' addresses behind Cloudflare
On nginx-proxy, before the vhost is enabled and when Cloudflare announces new networks:
```bash
for v in 4 6; do curl -fsS https://www.cloudflare.com/ips-v$v; echo; done \
  | sed -n 's/^\([0-9a-f.:]*\/[0-9]*\)$/set_real_ip_from \1;/p' > /etc/nginx/cloudflare-networks.conf
nginx -t && systemctl reload nginx
```

## DNS
`riskybuyer.com` + `www` → A record to the server's public address, on Cloudflare.
Use DNS-only (grey cloud) during first certbot issuance, then proxied is fine.
