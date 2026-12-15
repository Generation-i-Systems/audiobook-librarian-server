# Proxmox container install

`deploy/proxmox/librarian-ct.sh` creates an unprivileged Debian 13 container on a Proxmox VE host that runs the
server (Caddy from the official Caddy apt repository, php-fpm, a Redis for the queue and cache) and installs `update` inside it, in the style of the
community scripts. It is the same layout as the Inkyard container.

```bash
# on the Proxmox host, as root
DB_HOST=192.168.10.242 DB_USERNAME=librarian DB_PASSWORD=... ENV_SEED=/root/primary.env \
  deploy/proxmox/librarian-ct.sh create            # add --release, --tag NAME or --branch NAME to pick a channel
deploy/proxmox/librarian-ct.sh -n create           # dry run: print every step, change nothing
```

Settings are environment variables; the list is at the top of `librarian-ct.sh`. The defaults match the saturn
host: `PUBLIC_URL=https://books.saturn.generation-i.com`, books from `/mnt/data1/audiobooks` on the host
(an NFS mount) bind-mounted at `/media/audiobooks` in the container, so paths in the database mean the same thing on
both servers.

## Updating

Inside the container (or `pct exec CTID -- update`):

| Command | Effect |
| --- | --- |
| `update` | follow the remembered channel (default: branch `main`) |
| `update --branch NAME` | follow a branch |
| `update --tag NAME` | deploy one tag |
| `update --release [TAG]` | newest `vMAJOR.MINOR.PATCH` tag (pre-releases are skipped), or the named release tag |
| `update --auto-update` / `--no-auto-update` | start / stop the timer that deploys new commits of the channel on its own |
| `update --auto` | what that timer runs: like `update`, but skips a commit that already failed to deploy |
| `update --check` / `--status` | is an update available / what is deployed |
| `update --rollback` | swap back to the previous build (the database is not rolled back) |
| `update --force`, `--no-migrate` | rebuild the same commit / skip migrations for this run |
| `update -n`, `-v` | dry run / more detail |

Automatic deploys: `update --release --auto-update` makes the container follow release tags and enables
`librarian-update.timer`, which runs `update --auto` every 10 minutes (ten minutes after boot at the earliest). Tags are
cut by the Release workflow when `develop` is merged into `main` ([RELEASING.md](RELEASING.md)). The timer only
pulls from GitHub, so nothing needs to reach the container. `update --status` shows `auto: on (timer)`; follow
a run with `journalctl -u librarian-update`.

The container clones the repository over SSH with a read-only deploy key it generates; `create` prints the public
key and waits until it is added on GitHub. Releases are tags, so no API token is needed.

Each update builds in `/opt/librarian/releases/<id>` (`composer install --no-dev`, `npm ci && npm run build`),
shares `/var/lib/librarian/storage` and `/etc/librarian/librarian.env` between builds, runs forward-only migrations,
caches config/routes/views, flips `/opt/librarian/current`, reloads php-fpm, Caddy and the workers, and waits for
`/up`. A build that is not healthy is swapped back. The updater, units, Caddyfile and PHP settings are re-installed
from the commit being deployed on every update, so change settings in `/etc/librarian/librarian.env` and
`/etc/librarian/update.conf`, not in those files.

## First build

`composer install` downloads about 300 MB of packages from GitHub. GitHub allows 60 unauthenticated archive
downloads an hour, after which Composer falls back to cloning whole repositories, which can take hours on a slow
link. Either put a token in `/etc/librarian/composer-auth.json`
(`{"github-oauth": {"github.com": "TOKEN"}}`, read by `update` as `COMPOSER_AUTH`), or seed Composer's cache from a
machine that already has it: `tar -C ~/.cache/composer -cf - files | ssh HOST 'pct exec CTID -- tar -C
/root/.cache/composer -xf -'`. Later updates reuse the container's cache.

## Shared database

For now the container uses the primary server's database (`DB_HOST`). Consequences:

- The primary's MariaDB must listen on the LAN and have a user that may connect from the container. Grant it only
  on the application schemas.
- Migrations run from whichever server updates first. They are forward-only, and a `mysqldump` is written to
  `/var/backups/librarian` before pending migrations run, but nothing restores it automatically (a restore would
  also overwrite the other server's data). Update both servers together and keep them on compatible commits.
- The queue worker runs here against the container's own Redis. The scheduler is off (`ENABLE_SCHEDULER=0` in
  `/etc/librarian/update.conf`) so scheduled jobs do not run twice against one database.
- Use the same `APP_KEY` as the primary (copy it with `ENV_SEED`), or encrypted values will not decrypt.

Application-level clustering, where each server keeps its own database and they exchange update packets, replaces
this later.

## Books

`BOOKS_HOST_PATH` is passed into the unprivileged container with uid 33 (`www-data`) and gid 29 (`audio`) mapped to
the same ids on the host (`lxc.idmap` lines in the container config and `root:33:1`/`root:29:1` in the host's
`/etc/subuid`/`/etc/subgid`). Book folders are group-writable by `audio`, so imports and moves done here are owned
like the primary's. The host mounts are `soft` NFS mounts: a stalled NFS server can fail a write instead of
blocking it.

`FILE_DELIVERY` stays `php`. To let Caddy send book files, see [FILE_DELIVERY.md](FILE_DELIVERY.md); the Caddyfile
is `deploy/proxmox/Caddyfile`.

## TLS

The container speaks plain HTTP on port 80 and trusts private-range proxies for the client address (`trusted_proxies`, which needs Caddy 2.7+; Debian's own package is too old). Point the
existing reverse proxy for the public name at `http://<container-ip>:80`. A later step can let Caddy in the
container obtain its own certificate through the DNS provider.

## Tests

`deploy/proxmox/librarian-update-test.sh` checks channel resolution (branch, tag, newest release) and option
parsing against a throwaway repository.
