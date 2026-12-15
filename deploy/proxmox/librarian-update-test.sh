#!/usr/bin/env bash
# Tests ref resolution and option parsing in librarian-update against a throwaway repository.
set -euo pipefail
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_PREFIX

here="$(CDPATH="" cd -- "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

git_in() {
  git -C "$work/origin" -c user.name=t -c user.email=t@example.com "$@"
}

commit_as() {
  git_in commit --quiet --allow-empty -m "$1"
}

git init --quiet -b main "$work/origin"
commit_as first
git_in tag v1.2.0
commit_as second
git_in tag v1.10.0
git_in tag v2.0.0-rc1
git_in tag nightly
commit_as third
git_in branch feature/x
git clone --quiet "$work/origin" "$work/src"

export LIBRARIAN_BASE="$work/base"
export LIBRARIAN_SRC="$work/src"
export LIBRARIAN_UPDATE_CONF="$work/update.conf"
export LIBRARIAN_ENV_FILE="$work/librarian.env"
# shellcheck source=librarian-update
. "$here/librarian-update"

failures=0
expect() {
  local name="$1" want="$2" got="$3"
  if [[ "$want" != "$got" ]]; then
    echo "FAIL $name: wanted '$want', got '$got'"
    failures=$((failures + 1))
  fi
}

rev() {
  git -C "$work/origin" rev-parse "$1^{commit}"
}

resolved() {
  REF_KIND="$1" REF_NAME="$2"
  resolve_ref
  echo "$COMMIT $LABEL"
}

expect "branch follows its tip" "$(rev main) branch main" "$(resolved branch main)"
expect "branch with a slash" "$(rev feature/x) branch feature/x" "$(resolved branch feature/x)"
expect "tag resolves to its commit" "$(rev nightly) tag nightly" "$(resolved tag nightly)"
expect "newest release orders versions numerically and skips prereleases" \
  "$(rev v1.10.0) release v1.10.0" "$(resolved release latest)"
expect "named release" "$(rev v1.2.0) release v1.2.0" "$(resolved release v1.2.0)"
expect "latest_release_tag" "v1.10.0" "$(latest_release_tag)"

(resolved branch missing >/dev/null 2>&1) && expect "missing branch fails" "failure" "success"
(resolved tag missing >/dev/null 2>&1) && expect "missing tag fails" "failure" "success"

parse_args --release
expect "--release defaults to latest" "release latest" "$REF_KIND $REF_NAME"
parse_args --release v1.2.0 --force
expect "--release with a tag" "release v1.2.0 1" "$REF_KIND $REF_NAME $FORCE"
parse_args --release --force
expect "--release followed by a flag stays latest" "release latest 1" "$REF_KIND $REF_NAME $FORCE"
parse_args --tag nightly
expect "--tag" "tag nightly" "$REF_KIND $REF_NAME"
parse_args --branch main --check
expect "--check" "branch main check" "$REF_KIND $REF_NAME $ACTION"
parse_args -n -vv
set +x
expect "-n and -vv" "1 2" "$DRY_RUN $VERBOSE"
set +x
parse_args --dry-run --verbose=3 --no-migrate
set +x
expect "--dry-run, --verbose=N and --no-migrate" "1 3 1" "$DRY_RUN $VERBOSE $SKIP_MIGRATE"
DRY_RUN=0
VERBOSE=0
set +x

parse_args --auto-update --auto
expect "--auto-update and --auto" "1 1" "$AUTO_UPDATE $AUTO"
parse_args --no-auto-update
expect "--no-auto-update" "0" "$AUTO_UPDATE"

load_config
expect "default channel" "branch main" "$REF_KIND $REF_NAME"
REF_KIND=release REF_NAME=v1.2.0 save_config
load_config
expect "channel is remembered" "release v1.2.0" "$REF_KIND $REF_NAME"

expect "auto-update is off by default" "0" "$AUTO_UPDATE"
AUTO_UPDATE=1 save_config
load_config
expect "auto-update is remembered" "1" "$AUTO_UPDATE"

printf "DB_PASSWORD='s3 cret'\nDB_HOST=db.example\n" >"$LIBRARIAN_ENV_FILE"
expect "env_value strips quotes" "s3 cret" "$(env_value DB_PASSWORD)"
expect "env_value plain" "db.example" "$(env_value DB_HOST)"

[[ "$failures" -eq 0 ]] || exit 1
echo "librarian-update tests passed"
