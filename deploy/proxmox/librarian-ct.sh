#!/usr/bin/env bash
# Creates and updates an Audiobook Librarian server container on Proxmox VE (run as root on the Proxmox host).
#
#   librarian-ct.sh [options] create [librarian-update options]     e.g. create --release
#   librarian-ct.sh [options] update CTID [librarian-update options]     e.g. update 127 --tag v1.2.0
#
# Options (before the command; later options go to librarian-update):
#   -n, --dry-run     show what would happen without changing anything
#   -v, --verbose     more detail (repeat, or --verbose=N, for more)
#   -h, --help        this help
#
# Settings come from the environment (defaults in brackets):
#   CTID [next free]  CT_HOSTNAME [librarian]  CORES [2]  MEMORY [2048 MiB]  SWAP [512]  DISK [16 GiB]
#   STORAGE [local-lvm or the first rootdir pool]  TEMPLATE_STORAGE [local]  BRIDGE [vmbr0]
#   IP [dhcp or a CIDR such as 192.168.10.50/24]  GATEWAY [none]  OS_TEMPLATE [debian-13-standard]
#   PUBLIC_URL [https://books.saturn.generation-i.com]
#   REPO_URL [git@github.com:Generation-i-Systems/audiobook-librarian-server.git]  KEY_WAIT [900 seconds]
#   BOOKS_HOST_PATH [/mnt/data1/audiobooks]   directory on this host (an NFS mount) bind-mounted into the container
#   BOOKS_CT_PATH [/media/audiobooks]         where it appears inside; keep it equal to the primary server's path
#   DB_HOST [required]  DB_PORT [3306]  DB_DATABASE DB_USERNAME DB_PASSWORD   (default: from ENV_SEED)
#   ENV_SEED [none]   a .env file (for example the primary server's) to copy API keys and settings from
#   AUTO_UPDATE [0]       deploy new commits of the channel automatically (a timer runs update --auto every 10 minutes)
#   ENABLE_SCHEDULER [0]  run the Laravel scheduler here; keep it 0 while another server shares the database
#
# The container shares the database of the primary server, so DB_HOST must be reachable from it. The books
# directory is passed through to an unprivileged container with gid 29 (audio) and uid 33 (www-data) mapped to
# the same ids on the host, so files written here are owned like the primary server's. A private repository is
# read with an SSH deploy key that the container generates; the script prints the public key and waits until the
# repository can be read. Inside the container run `update` (or `librarian-update`).

set -euo pipefail

CT_HOSTNAME="${CT_HOSTNAME:-librarian}"
CORES="${CORES:-2}"
MEMORY="${MEMORY:-2048}"
SWAP="${SWAP:-512}"
DISK="${DISK:-16}"
TEMPLATE_STORAGE="${TEMPLATE_STORAGE:-local}"
BRIDGE="${BRIDGE:-vmbr0}"
IP="${IP:-dhcp}"
GATEWAY="${GATEWAY:-}"
OS_TEMPLATE="${OS_TEMPLATE:-debian-13-standard}"
PUBLIC_URL="${PUBLIC_URL:-https://books.saturn.generation-i.com}"
REPO_URL="${REPO_URL:-git@github.com:Generation-i-Systems/audiobook-librarian-server.git}"
KEY_WAIT="${KEY_WAIT:-900}"
BOOKS_HOST_PATH="${BOOKS_HOST_PATH:-/mnt/data1/audiobooks}"
BOOKS_CT_PATH="${BOOKS_CT_PATH:-/media/audiobooks}"
DB_HOST="${DB_HOST:-}"
DB_PORT="${DB_PORT:-3306}"
ENV_SEED="${ENV_SEED:-}"
ENABLE_SCHEDULER="${ENABLE_SCHEDULER:-0}"
AUTO_UPDATE="${AUTO_UPDATE:-0}"
DEPLOY_KEY=/root/.ssh/librarian_deploy
WEB_UID=33
AUDIO_GID=29
PACKAGES="php-fpm php-cli php-mysql php-sqlite3 php-gd php-mbstring php-xml php-zip php-intl php-bcmath php-curl \
php-redis redis-server composer nodejs npm ffmpeg git curl ca-certificates openssh-client mariadb-client unzip"

DRY_RUN=0
VERBOSE=0
CTID="${CTID:-}"

die() {
  echo "librarian-ct: $*" >&2
  exit 1
}

log() {
  echo "==> $*"
}

vlog() {
  if ((VERBOSE >= 1)); then
    echo "    $*"
  fi
}

run() {
  if ((DRY_RUN)); then
    echo "[dry-run] $*"
    return 0
  fi
  vlog "$*"
  "$@"
}

ct() {
  run pct exec "$CTID" -- "$@"
}

usage() {
  sed -n '2,28p' "$0" | sed 's/^# \{0,1\}//'
}

parse_flags() {
  while (($#)); do
    case "$1" in
      -n | --dry-run) DRY_RUN=1 ;;
      -v | --verbose) VERBOSE=$((VERBOSE + 1)) ;;
      -vv) VERBOSE=$((VERBOSE + 2)) ;;
      -vvv) VERBOSE=$((VERBOSE + 3)) ;;
      --verbose=*) VERBOSE="${1#--verbose=}" ;;
      -h | --help) usage; exit 0 ;;
      *) break ;;
    esac
    shift
  done
  [[ "$VERBOSE" =~ ^[0-9]+$ ]] || die "--verbose needs a number"
  if ((VERBOSE >= 2)); then
    set -x
  fi
  REMAINING=("$@")
}

require_proxmox() {
  command -v pct >/dev/null || die "run this on a Proxmox VE host"
  command -v pvesm >/dev/null || die "run this on a Proxmox VE host"
  [[ "$EUID" -eq 0 ]] || die "run as root"
}

pick_storage() {
  if [[ -z "${STORAGE:-}" ]]; then
    if pvesm status -content rootdir | awk 'NR>1 {print $1}' | grep -qx local-lvm; then
      STORAGE=local-lvm
    else
      STORAGE="$(pvesm status -content rootdir | awk 'NR==2 {print $1}')"
    fi
  fi
  [[ -n "$STORAGE" ]] || die "no storage that can hold containers"
}

ensure_template() {
  TEMPLATE="$(pveam list "$TEMPLATE_STORAGE" | awk -v p="$OS_TEMPLATE" '$1 ~ p {print $1}' | sort -V | tail -1)"
  if [[ -z "$TEMPLATE" ]]; then
    run pveam update >/dev/null
    local available
    available="$(pveam available --section system | awk -v p="$OS_TEMPLATE" '$2 ~ p {print $2}' | sort -V | tail -1)"
    [[ -n "$available" ]] || die "no $OS_TEMPLATE template available"
    log "Downloading $available"
    run pveam download "$TEMPLATE_STORAGE" "$available" >/dev/null
    TEMPLATE="$TEMPLATE_STORAGE:vztmpl/$available"
  fi
}

check_inputs() {
  [[ -n "$DB_HOST" ]] || die "set DB_HOST to the database server the container should share"
  [[ -d "$BOOKS_HOST_PATH" ]] || die "BOOKS_HOST_PATH $BOOKS_HOST_PATH does not exist on this host"
  [[ -z "$ENV_SEED" || -f "$ENV_SEED" ]] || die "ENV_SEED $ENV_SEED is not a file"
}

ensure_id_maps() {
  local file id
  for file in "subuid:$WEB_UID" "subgid:$AUDIO_GID"; do
    id="${file#*:}"
    file="/etc/${file%%:*}"
    grep -qx "root:$id:1" "$file" || run bash -c "echo 'root:$id:1' >> '$file'"
  done
}

write_lxc_config() {
  local conf="/etc/pve/lxc/$CTID.conf"
  log "Passing uid $WEB_UID and gid $AUDIO_GID through to the host for the book files"
  if ((DRY_RUN)); then
    echo "[dry-run] append lxc.idmap lines for uid $WEB_UID and gid $AUDIO_GID to $conf"
    return 0
  fi
  cat >>"$conf" <<EOF
lxc.idmap: u 0 100000 $WEB_UID
lxc.idmap: u $WEB_UID $WEB_UID 1
lxc.idmap: u $((WEB_UID + 1)) $((100000 + WEB_UID + 1)) $((65536 - WEB_UID - 1))
lxc.idmap: g 0 100000 $AUDIO_GID
lxc.idmap: g $AUDIO_GID $AUDIO_GID 1
lxc.idmap: g $((AUDIO_GID + 1)) $((100000 + AUDIO_GID + 1)) $((65536 - AUDIO_GID - 1))
EOF
}

create_container() {
  local net="name=eth0,bridge=$BRIDGE,ip=$IP"
  [[ "$IP" != dhcp && -n "$GATEWAY" ]] && net="$net,gw=$GATEWAY"
  log "Creating container $CTID ($CT_HOSTNAME) on $STORAGE"
  run pct create "$CTID" "$TEMPLATE" \
    --hostname "$CT_HOSTNAME" --cores "$CORES" --memory "$MEMORY" --swap "$SWAP" \
    --rootfs "$STORAGE:$DISK" --net0 "$net" --unprivileged 1 --features nesting=1 --onboot 1 --timezone host \
    --mp0 "$BOOKS_HOST_PATH,mp=$BOOKS_CT_PATH" \
    --tags "audiobook;librarian" \
    --description "Audiobook Librarian server. Update with: pct exec $CTID -- update" >/dev/null
  write_lxc_config
  run pct start "$CTID"
  ((DRY_RUN)) && return 0
  local _
  for _ in $(seq 1 30); do
    ct getent hosts deb.debian.org >/dev/null 2>&1 && return 0
    sleep 2
  done
  die "the container has no network"
}

install_packages() {
  log "Installing PHP, Caddy (official repository), Redis, Node and ffmpeg"
  ct bash -euo pipefail -c "
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq $PACKAGES gnupg >/dev/null
    curl -fsSL https://dl.cloudsmith.io/public/caddy/stable/gpg.key | gpg --dearmor --yes -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
    curl -fsSL https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt -o /etc/apt/sources.list.d/caddy-stable.list
    apt-get update -qq
    apt-get install -y -qq caddy >/dev/null
    apt-get clean
    usermod -aG audio www-data
    install -d /opt/librarian/releases /etc/librarian /var/lib/librarian
    systemctl enable --quiet redis-server
  "
}

authorise_repository() {
  if [[ "$REPO_URL" != git@* && "$REPO_URL" != ssh://* ]]; then
    return 0
  fi
  log "Creating the repository deploy key"
  ct bash -euo pipefail -c "
    install -d -m 700 /root/.ssh
    [[ -f $DEPLOY_KEY ]] || ssh-keygen -q -t ed25519 -N '' -C 'librarian-ct $CT_HOSTNAME' -f $DEPLOY_KEY
    cat >/root/.ssh/config <<'EOF'
Host github.com
  IdentityFile $DEPLOY_KEY
  IdentitiesOnly yes
  StrictHostKeyChecking accept-new
EOF
    chmod 600 /root/.ssh/config
  "
  ((DRY_RUN)) && return 0
  echo "DEPLOY_KEY: $(pct exec "$CTID" -- cat "$DEPLOY_KEY.pub")"
  echo "Add that key as a read-only deploy key on the repository; waiting up to ${KEY_WAIT}s for it to work."
  local waited=0
  until pct exec "$CTID" -- git ls-remote "$REPO_URL" HEAD >/dev/null 2>&1; do
    waited=$((waited + 5))
    ((waited < KEY_WAIT)) || die "the repository is still not readable with the deploy key"
    sleep 5
  done
  log "The repository is readable"
}

install_updater() {
  log "Cloning the repository"
  ct git clone --quiet --filter=blob:none "$REPO_URL" /opt/librarian/src
  ct bash -euo pipefail -c '
    install -m 755 /opt/librarian/src/deploy/proxmox/librarian-update /usr/local/bin/librarian-update
    ln -sf /usr/local/bin/librarian-update /usr/bin/update
  '
}

# Prints KEY=VALUE, quoting values that .env would misread.
env_line() {
  local value="$2"
  [[ "$value" != *"'"* ]] || die "$1 contains a single quote, which cannot be written to .env"
  if [[ "$value" =~ ^[A-Za-z0-9_./:@,+=-]*$ ]]; then
    printf '%s=%s\n' "$1" "$value"
  else
    printf "%s='%s'\n" "$1" "$value"
  fi
}

# Replaces KEY in the env file at $1 (appends it when absent).
set_env() {
  local file="$1" key="$2" value="$3"
  grep -v "^$key=" "$file" >"$file.tmp" || true
  env_line "$key" "$value" >>"$file.tmp"
  mv "$file.tmp" "$file"
}

seed_value() {
  [[ -n "$ENV_SEED" ]] || return 0
  sed -n "s/^$1=//p" "$ENV_SEED" | tail -1 | sed -e "s/^['\"]//" -e "s/['\"]$//"
}

build_env_file() {
  local file="$1" main_hosts public_host
  if [[ -n "$ENV_SEED" ]]; then
    cp "$ENV_SEED" "$file"
  else
    pct exec "$CTID" -- cat /opt/librarian/src/.env.example >"$file"
  fi
  public_host="${PUBLIC_URL#*://}"
  public_host="${public_host%%/*}"
  main_hosts="$(seed_value LIBRARY_PROFILE_MAIN_HOSTS)"
  set_env "$file" APP_ENV production
  set_env "$file" APP_DEBUG false
  set_env "$file" APP_URL "$PUBLIC_URL"
  [[ -n "$(seed_value APP_KEY)" ]] || set_env "$file" APP_KEY "base64:$(openssl rand -base64 32)"
  set_env "$file" DB_CONNECTION mysql
  set_env "$file" DB_HOST "$DB_HOST"
  set_env "$file" DB_PORT "$DB_PORT"
  [[ -z "${DB_DATABASE:-}" ]] || set_env "$file" DB_DATABASE "$DB_DATABASE"
  [[ -z "${DB_USERNAME:-}" ]] || set_env "$file" DB_USERNAME "$DB_USERNAME"
  [[ -z "${DB_PASSWORD:-}" ]] || set_env "$file" DB_PASSWORD "$DB_PASSWORD"
  if [[ -n "$(seed_value DB_LIBRIVOX_DATABASE)" ]]; then
    set_env "$file" DB_LIBRIVOX_HOST "$DB_HOST"
    set_env "$file" DB_LIBRIVOX_PORT "$DB_PORT"
  fi
  set_env "$file" REDIS_HOST 127.0.0.1
  set_env "$file" REDIS_PASSWORD null
  set_env "$file" REDIS_PORT 6379
  set_env "$file" QUEUE_CONNECTION redis
  set_env "$file" CACHE_STORE redis
  set_env "$file" SESSION_DRIVER file
  set_env "$file" BOOK_STORAGE_PATH "$BOOKS_CT_PATH/books"
  set_env "$file" DELETED_BOOKS_PATH "$BOOKS_CT_PATH/trash"
  if [[ -n "$(seed_value LIBRARY_PROFILE_LIBRIVOX_BOOK_STORAGE_PATH)" ]]; then
    set_env "$file" LIBRARY_PROFILE_LIBRIVOX_BOOK_STORAGE_PATH "$BOOKS_CT_PATH/librivox"
  fi
  if [[ -n "$main_hosts" ]]; then
    set_env "$file" LIBRARY_PROFILE_MAIN_HOSTS "$main_hosts,$public_host"
  fi
}

write_environment() {
  log "Writing /etc/librarian/librarian.env and update.conf"
  if ((DRY_RUN)); then
    echo "[dry-run] merge ${ENV_SEED:-.env.example} with the container settings into /etc/librarian/librarian.env"
    return 0
  fi
  if pct exec "$CTID" -- test -f /etc/librarian/librarian.env; then
    log "Keeping the existing /etc/librarian/librarian.env"
  else
    local file
    file="$(mktemp)"
    chmod 600 "$file"
    build_env_file "$file"
    pct push "$CTID" "$file" /etc/librarian/librarian.env
    rm -f "$file"
    pct exec "$CTID" -- bash -c 'chown root:www-data /etc/librarian/librarian.env && chmod 640 /etc/librarian/librarian.env'
  fi
  pct exec "$CTID" -- bash -c "printf 'REF_KIND=branch\nREF_NAME=main\nENABLE_QUEUE=1\nENABLE_SCHEDULER=$ENABLE_SCHEDULER\nAUTO_UPDATE=$AUTO_UPDATE\n' >/etc/librarian/update.conf"
}

create() {
  check_inputs
  require_proxmox
  CTID="${CTID:-$(pvesh get /cluster/nextid)}"
  pick_storage
  ensure_template
  ensure_id_maps
  create_container
  install_packages
  authorise_repository
  install_updater
  write_environment
  log "Building and starting Audiobook Librarian"
  ct /usr/local/bin/librarian-update "$@"
  ((DRY_RUN)) && return 0
  local address
  address="$(pct exec "$CTID" -- hostname -I | awk '{print $1}')"
  echo
  echo "Audiobook Librarian container $CTID is running at http://$address"
  echo "Point the reverse proxy for $PUBLIC_URL at http://$address:80 and keep the container's ports off the internet."
  echo "Update later with: pct exec $CTID -- update [--branch NAME | --tag NAME | --release [TAG]]"
}

update() {
  require_proxmox
  CTID="${1:?usage: librarian-ct.sh update CTID [librarian-update options]}"
  shift
  ct /usr/local/bin/librarian-update "$@"
}

main() {
  parse_flags "$@"
  set -- "${REMAINING[@]+"${REMAINING[@]}"}"
  case "${1:-}" in
    create) shift; create "$@" ;;
    update) shift; update "$@" ;;
    *) usage; exit 1 ;;
  esac
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  main "$@"
fi
