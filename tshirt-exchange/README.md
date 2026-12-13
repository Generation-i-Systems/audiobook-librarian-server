# Family T-Shirt Exchange

A sign-up page and secret draw for a family T-shirt exchange. Everyone registers a name and shirt size and picks
their **family group**. The draw gives each person one person to buy a shirt for, and **never someone from the
same family group**. Nobody sees anyone else's draw, and the organizer never sees it either.

- Public page `/`: sign up (name, size, family group or a new one). Returns a private link `/me/<token>`.
- Private page `/me/<token>`: edit your name/size; after the draw, shows who you got and their size.
- Organizer page `/admin` (password): add/edit/remove people (register people yourself), rename groups,
  copy anyone's private link, see a size tally for ordering, close registration, draw, or discard the draw.

A group may not be more than half of everyone; the organizer page says so before drawing.

## Run locally

Needs Node 22.13+ (uses the built-in `node:sqlite`; no npm packages).

```bash
ADMIN_PASSWORD=choose-one PORT=3000 node server.js     # data in data/exchange.sqlite (DATA_FILE to change)
npm test
```

Set `BASE_PATH=/t-shirt-exchange` to serve under a path prefix. Set `TRUST_PROXY=1` behind a reverse proxy so rate limits use `X-Forwarded-For`.

## Deploy on Saturn (no container)

It runs as a plain systemd service on the Saturn host, listening on `127.0.0.1:3100`. As root, from this directory:

```bash
deploy/install.sh -n                 # preview; add --install-node if the host has no Node 22.13+
deploy/install.sh                    # install; re-run after code changes to update (database is kept)
```

It copies the app to `/opt/tshirt-exchange`, keeps the SQLite database in `/var/lib/tshirt-exchange`, writes the
settings and a generated organizer password (printed once) to `/etc/tshirt-exchange/env`, and starts the
`tshirt-exchange` service. It then prints the Caddy rule (also in `deploy/Caddyfile.snippet`): add it inside the existing
`saturn.generation-i.com { }` block, then `caddy validate --config /etc/caddy/Caddyfile && systemctl reload caddy`.
Give out
`https://saturn.generation-i.com/t-shirt-exchange/`. Change the path or port with `BASE_PATH` and `PORT`.

## Privacy notes

- A private link is the only credential a participant has; anyone with it sees that person's draw result.
  The organizer can copy links for people who lose theirs, which also means the organizer can open them.
- The public page never lists participant names.
