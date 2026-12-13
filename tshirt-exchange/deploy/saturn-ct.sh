#!/usr/bin/env bash
# Creates and updates the T-shirt exchange container on the Saturn Proxmox host (run as root on the host).
#
#   saturn-ct.sh [options] create        build a new Debian 13 container and start the app
#   saturn-ct.sh [options] update CTID   copy the current source into the container and restart
#
# Options (before the command):
#   -n, --dry-run     show what would happen without changing anything
#   -v, --verbose     more detail (repeat, or --verbose=N, for more)
#   -h, --help        this help
#
# Settings come from the environment (defaults in brackets):
#   CTID [next free]  CT_HOSTNAME [tshirts]  CORES [1]  MEMORY [512 MiB]  SWAP [256]  DISK [4 GiB]
#   STORAGE [local-lvm or first rootdir pool]  TEMPLATE_STORAGE [local]  BRIDGE [vmbr0]
#   IP [dhcp or a CIDR such as 192.168.10.51/24]  GATEWAY [none]  OS_TEMPLATE [debian-13-standard]
#   BASE_PATH [/t-shirt-exchange]  PUBLIC_URL [https://saturn.generation-i.com/t-shirt-exchange]
#   ADMIN_PASSWORD [generated, printed once, kept in /etc/tshirts/tshirts.env inside the container]
#
# The app listens on port 80 inside the container with its SQLite database in /var/lib/tshirts. On the reverse
# proxy for saturn.generation-i.com, send the BASE_PATH location to http://<container-ip>:80 (with or without
# stripping the prefix) and pass X-Forwarded-For (TRUST_PROXY=1 is set).

set -euo pipefail

CT_HOSTNAME="${CT_HOSTNAME:-tshirts}"
CORES="${CORES:-1}"
MEMORY="${MEMORY:-512}"
SWAP="${SWAP:-256}"
DISK="${DISK:-4}"
TEMPLATE_STORAGE="${TEMPLATE_STORAGE:-local}"
BRIDGE="${BRIDGE:-vmbr0}"
IP="${IP:-dhcp}"
GATEWAY="${GATEWAY:-}"
OS_TEMPLATE="${OS_TEMPLATE:-debian-13-standard}"
BASE_PATH="${BASE_PATH:-/t-shirt-exchange}"
PUBLIC_URL="${PUBLIC_URL:-https://saturn.generation-i.com$BASE_PATH}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-}"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DRY_RUN=0
VERBOSE=0
CTID="${CTID:-}"

die() { echo "saturn-ct: $*" >&2; exit 1; }
log() { echo "==> $*"; }
vlog() { if ((VERBOSE >= 1)); then echo "    $*"; fi; }

run() {
  if ((DRY_RUN)); then
    echo "[dry-run] $*"
    return 0
  fi
  vlog "$*"
  "$@"
}

ct() { run pct exec "$CTID" -- "$@"; }
usage() { sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'; }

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
  if ((VERBOSE >= 2)); then set -x; fi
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

create_container() {
  local net="name=eth0,bridge=$BRIDGE,ip=$IP"
  [[ "$IP" != dhcp && -n "$GATEWAY" ]] && net="$net,gw=$GATEWAY"
  log "Creating container $CTID ($CT_HOSTNAME) on $STORAGE"
  run pct create "$CTID" "$TEMPLATE" \
    --hostname "$CT_HOSTNAME" --cores "$CORES" --memory "$MEMORY" --swap "$SWAP" \
    --rootfs "$STORAGE:$DISK" --net0 "$net" --unprivileged 1 --features nesting=1 --onboot 1 --timezone host \
    --tags "tshirts" \
    --description "Family T-shirt exchange. Update with: saturn-ct.sh update $CTID" >/dev/null
  run pct start "$CTID"
  ((DRY_RUN)) && return 0
  local _
  for _ in $(seq 1 30); do
    ct getent hosts deb.debian.org >/dev/null 2>&1 && return 0
    sleep 2
  done
  die "the container has no network"
}

# node:sqlite needs Node 22.13 or newer; Debian 13 ships Node 20, so use NodeSource's 22.x.
install_node() {
  log "Installing Node.js 22"
  ct bash -euo pipefail -c '
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq ca-certificates curl gnupg >/dev/null
    curl -fsSL https://deb.nodesource.com/setup_22.x | bash - >/dev/null
    apt-get install -y -qq nodejs >/dev/null
    node -e "const [a,b]=process.versions.node.split(\".\").map(Number); if (a<22||(a===22&&b<13)) process.exit(1)"
    id -u tshirts >/dev/null 2>&1 || useradd --system --home /var/lib/tshirts --shell /usr/sbin/nologin tshirts
    install -d -o tshirts -g tshirts -m 750 /var/lib/tshirts
    install -d /opt/tshirts /etc/tshirts
  '
}

push_source() {
  log "Copying the app into the container"
  if ((DRY_RUN)); then
    echo "[dry-run] tar $SRC_DIR (server.js lib public package.json) | pct exec $CTID -- tar -C /opt/tshirts -xf -"
    return 0
  fi
  tar -C "$SRC_DIR" -cf - server.js package.json lib public | pct exec "$CTID" -- tar -C /opt/tshirts -xf -
}

write_service() {
  log "Writing the systemd service"
  if ((DRY_RUN)); then
    echo "[dry-run] write /etc/tshirts/tshirts.env and /etc/systemd/system/tshirts.service"
    return 0
  fi
  if ! pct exec "$CTID" -- test -f /etc/tshirts/tshirts.env; then
    local pw="${ADMIN_PASSWORD:-$(openssl rand -base64 18 | tr -d '/+=')}"
    pct exec "$CTID" -- bash -c "umask 077; printf 'PORT=80\nTRUST_PROXY=1\nBASE_PATH=$BASE_PATH\nDATA_FILE=/var/lib/tshirts/exchange.sqlite\nADMIN_PASSWORD=%s\n' '$pw' > /etc/tshirts/tshirts.env"
    echo "ORGANIZER PASSWORD: $pw   (stored in /etc/tshirts/tshirts.env in the container)"
  fi
  pct exec "$CTID" -- bash -c 'cat > /etc/systemd/system/tshirts.service <<UNIT
[Unit]
Description=Family T-shirt exchange
After=network.target

[Service]
User=tshirts
EnvironmentFile=/etc/tshirts/tshirts.env
WorkingDirectory=/opt/tshirts
ExecStart=/usr/bin/node --disable-warning=ExperimentalWarning server.js
Restart=on-failure
AmbientCapabilities=CAP_NET_BIND_SERVICE
NoNewPrivileges=true
ProtectSystem=strict
ReadWritePaths=/var/lib/tshirts
PrivateTmp=true

[Install]
WantedBy=multi-user.target
UNIT
chmod 640 /etc/tshirts/tshirts.env; chgrp tshirts /etc/tshirts/tshirts.env
systemctl daemon-reload && systemctl enable --quiet tshirts && systemctl restart tshirts'
}

check_health() {
  ((DRY_RUN)) && return 0
  local _
  for _ in $(seq 1 15); do
    pct exec "$CTID" -- curl -fsS http://127.0.0.1/up >/dev/null 2>&1 && { log "Healthy"; return 0; }
    sleep 1
  done
  die "the app did not answer on /up; see: pct exec $CTID -- journalctl -u tshirts -n 50"
}

create() {
  require_proxmox
  CTID="${CTID:-$(pvesh get /cluster/nextid)}"
  pick_storage
  ensure_template
  create_container
  install_node
  push_source
  write_service
  check_health
  ((DRY_RUN)) && return 0
  local address
  address="$(pct exec "$CTID" -- hostname -I | awk '{print $1}')"
  echo
  echo "T-shirt exchange container $CTID is running at http://$address"
  echo "On the reverse proxy for saturn.generation-i.com, route $BASE_PATH/ to http://$address:80. Sign-up page: $PUBLIC_URL/  Organizer: $PUBLIC_URL/admin"
  echo "Back up by copying /var/lib/tshirts out of the container (stop the service first for a perfectly consistent copy)."
}

update() {
  require_proxmox
  CTID="${1:?usage: saturn-ct.sh update CTID}"
  push_source
  ct systemctl restart tshirts
  check_health
}

main() {
  parse_flags "$@"
  set -- "${REMAINING[@]+"${REMAINING[@]}"}"
  case "${1:-}" in
    create) shift; create ;;
    update) shift; update "$@" ;;
    *) usage; exit 1 ;;
  esac
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  main "$@"
fi
