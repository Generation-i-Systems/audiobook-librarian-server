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

## Deploy on Saturn (Proxmox)

On the Proxmox host as root, from this directory:

```bash
deploy/saturn-ct.sh -n create        # preview
deploy/saturn-ct.sh create          # serves at https://saturn.generation-i.com/t-shirt-exchange
deploy/saturn-ct.sh update CTID      # after changing the code
```

It builds a small Debian 13 container with Node 22 and a systemd service on port 80, prints the organizer
password once (kept in `/etc/tshirts/tshirts.env`), and tells you the address to point the reverse proxy at: route `/t-shirt-exchange/` on saturn.generation-i.com to
`http://<container-ip>:80` (stripping the prefix or not both work). Give out
`https://saturn.generation-i.com/t-shirt-exchange/`. Change the path with `BASE_PATH`. The SQLite database is `/var/lib/tshirts/exchange.sqlite` inside the container.

## Privacy notes

- A private link is the only credential a participant has; anyone with it sees that person's draw result.
  The organizer can copy links for people who lose theirs, which also means the organizer can open them.
- The public page never lists participant names.
