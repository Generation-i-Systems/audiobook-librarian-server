#!/usr/bin/env bash
# Installs or updates the T-shirt exchange as a systemd service directly on this host (run as root).
# Safe to re-run: it copies the current source, keeps the existing database, password and settings, and restarts.
#
#   install.sh [options]
#
# Options:
#   -n, --dry-run       show what would happen without changing anything
#   -v, --verbose       more detail (repeat, or --verbose=N, for more)
#   --install-node      install Node.js 22 from NodeSource if this host has no Node 22.13+
#   -h, --help          this help
#
# Settings come from the environment (defaults in brackets):
#   APP_DIR [/opt/tshirt-exchange]  DATA_DIR [/var/lib/tshirt-exchange]  SERVICE_USER [tshirts]
#   PORT [3100]  HOST [127.0.0.1]  BASE_PATH [/t-shirt-exchange]  ADMIN_PASSWORD [generated, printed once]
#
# The app listens on HOST:PORT only; put it behind the web server that serves saturn.generation-i.com
# (the script prints Caddy and nginx snippets). The password and settings live in /etc/tshirt-exchange/env.

set -euo pipefail

APP_DIR="${APP_DIR:-/opt/tshirt-exchange}"
DATA_DIR="${DATA_DIR:-/var/lib/tshirt-exchange}"
SERVICE_USER="${SERVICE_USER:-tshirts}"
PORT="${PORT:-3100}"
HOST="${HOST:-127.0.0.1}"
BASE_PATH="${BASE_PATH:-/t-shirt-exchange}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-}"
ENV_FILE=/etc/tshirt-exchange/env
UNIT=/etc/systemd/system/tshirt-exchange.service
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DRY_RUN=0
VERBOSE=0
INSTALL_NODE=0

die() { echo "install: $*" >&2; exit 1; }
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

usage() { sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; }

parse_flags() {
  while (($#)); do
    case "$1" in
      -n | --dry-run) DRY_RUN=1 ;;
      -v | --verbose) VERBOSE=$((VERBOSE + 1)) ;;
      -vv) VERBOSE=$((VERBOSE + 2)) ;;
      -vvv) VERBOSE=$((VERBOSE + 3)) ;;
      --verbose=*) VERBOSE="${1#--verbose=}" ;;
      --install-node) INSTALL_NODE=1 ;;
      -h | --help) usage; exit 0 ;;
      *) die "unknown option $1 (try --help)" ;;
    esac
    shift
  done
  [[ "$VERBOSE" =~ ^[0-9]+$ ]] || die "--verbose needs a number"
  if ((VERBOSE >= 2)); then set -x; fi
}

node_ok() {
  command -v node >/dev/null && node -e 'const [a,b]=process.versions.node.split(".").map(Number); process.exit(a>22||(a===22&&b>=13)?0:1)'
}

ensure_node() {
  if node_ok; then
    vlog "node $(node -v) is fine"
    return 0
  fi
  if ((!INSTALL_NODE)); then
    die "needs Node.js 22.13+ (found: $(node -v 2>/dev/null || echo none)). Re-run with --install-node to install it from NodeSource."
  fi
  log "Installing Node.js 22 from NodeSource"
  if ((DRY_RUN)); then
    echo "[dry-run] curl -fsSL https://deb.nodesource.com/setup_22.x | bash -; apt-get install -y nodejs"
    return 0
  fi
  apt-get install -y -qq ca-certificates curl >/dev/null
  curl -fsSL https://deb.nodesource.com/setup_22.x | bash - >/dev/null
  apt-get install -y -qq nodejs >/dev/null
  node_ok || die "Node 22.13+ is still not available"
}

install_files() {
  log "Installing the app into $APP_DIR (database and settings are kept)"
  if ! id -u "$SERVICE_USER" >/dev/null 2>&1; then
    run useradd --system --home "$DATA_DIR" --shell /usr/sbin/nologin "$SERVICE_USER"
  fi
  run install -d "$APP_DIR" /etc/tshirt-exchange
  run install -d -o "$SERVICE_USER" -g "$SERVICE_USER" -m 750 "$DATA_DIR"
  if ((DRY_RUN)); then
    echo "[dry-run] copy server.js package.json lib public from $SRC_DIR to $APP_DIR"
    return 0
  fi
  tar -C "$SRC_DIR" -cf - server.js package.json lib public | tar -C "$APP_DIR" -xf -
  chown -R root:root "$APP_DIR"
}

write_env() {
  if [[ -f "$ENV_FILE" ]]; then
    log "Keeping the existing $ENV_FILE"
    return 0
  fi
  log "Writing $ENV_FILE"
  if ((DRY_RUN)); then
    echo "[dry-run] write $ENV_FILE (PORT, HOST, BASE_PATH, DATA_FILE, TRUST_PROXY, ADMIN_PASSWORD)"
    return 0
  fi
  local pw="${ADMIN_PASSWORD:-$(openssl rand -base64 18 | tr -d '/+=')}"
  (
    umask 077
    printf 'PORT=%s\nHOST=%s\nBASE_PATH=%s\nTRUST_PROXY=1\nDATA_FILE=%s/exchange.sqlite\nADMIN_PASSWORD=%s\n' \
      "$PORT" "$HOST" "$BASE_PATH" "$DATA_DIR" "$pw" >"$ENV_FILE"
  )
  chgrp "$SERVICE_USER" "$ENV_FILE"
  chmod 640 "$ENV_FILE"
  echo "ORGANIZER PASSWORD: $pw   (kept in $ENV_FILE)"
}

write_unit() {
  log "Writing the systemd service"
  if ((DRY_RUN)); then
    echo "[dry-run] write $UNIT; systemctl daemon-reload; enable and restart tshirt-exchange"
    return 0
  fi
  cat >"$UNIT" <<UNITEOF
[Unit]
Description=Family T-shirt exchange
After=network.target

[Service]
User=$SERVICE_USER
EnvironmentFile=$ENV_FILE
WorkingDirectory=$APP_DIR
ExecStart=$(command -v node) --disable-warning=ExperimentalWarning server.js
Restart=on-failure
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
ReadWritePaths=$DATA_DIR

[Install]
WantedBy=multi-user.target
UNITEOF
  systemctl daemon-reload
  systemctl enable --quiet tshirt-exchange
  systemctl restart tshirt-exchange
}

check_health() {
  ((DRY_RUN)) && return 0
  local port _
  port="$(sed -n 's/^PORT=//p' "$ENV_FILE")"
  for _ in $(seq 1 15); do
    if curl -fsS "http://127.0.0.1:$port/up" >/dev/null 2>&1; then
      log "Healthy on port $port"
      return 0
    fi
    sleep 1
  done
  die "no answer on /up; see: journalctl -u tshirt-exchange -n 50"
}

print_proxy_help() {
  local base port
  base="$(sed -n 's/^BASE_PATH=//p' "$ENV_FILE")"
  port="$(sed -n 's/^PORT=//p' "$ENV_FILE")"
  cat <<EOF

Running on 127.0.0.1:$port. Add a rule to the Caddyfile for saturn.generation-i.com:

  Caddy (inside the saturn.generation-i.com { } block; also in deploy/Caddyfile.snippet):

      @tshirt path ${base} ${base}/*
      handle @tshirt {
          reverse_proxy 127.0.0.1:$port
      }

  then: caddy validate --config /etc/caddy/Caddyfile && systemctl reload caddy

Share: https://saturn.generation-i.com${base}/     Organizer: https://saturn.generation-i.com${base}/admin
Logs:  journalctl -u tshirt-exchange     Data: $DATA_DIR/exchange.sqlite (copy it to back up)
EOF
}

main() {
  parse_flags "$@"
  if [[ "$EUID" -ne 0 && "$DRY_RUN" -eq 0 ]]; then
    die "run as root"
  fi
  ensure_node
  install_files
  write_env
  write_unit
  check_health
  if ((!DRY_RUN)); then
    print_proxy_help
  fi
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  main "$@"
fi
