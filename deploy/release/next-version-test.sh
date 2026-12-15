#!/usr/bin/env bash
# Tests next-version.sh against throwaway repositories.
set -euo pipefail
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_PREFIX

here="$(CDPATH="" cd -- "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

failures=0
expect() {
  local name="$1" want="$2" got="$3"
  if [[ "$want" != "$got" ]]; then
    echo "FAIL $name: wanted '$want', got '$got'"
    failures=$((failures + 1))
  fi
}

new_repo() {
  rm -rf "$work/repo"
  git init --quiet -b main "$work/repo"
}

commit_as() {
  git -C "$work/repo" -c user.name=t -c user.email=t@example.com commit --quiet --allow-empty -m "$1"
}

next() {
  (cd "$work/repo" && "$here/next-version.sh" "$@")
}

new_repo
commit_as "chore: scaffold"
expect "only a chore is not a release" "" "$(next)"
commit_as "fix(import): handle empty tags"
expect "first release starts from v0.0.0" "v0.0.1" "$(next)"
git -C "$work/repo" tag v1.4.9
expect "a tagged HEAD has nothing to release" "" "$(next)"

commit_as "docs: explain deploys"
commit_as "test: cover deploys"
expect "docs and tests alone do not release" "" "$(next)"
commit_as "update composer packages"
expect "an unprefixed commit is a patch" "v1.4.10" "$(next)"
commit_as "feat(lists): share lists"
expect "feat is a minor bump and resets the patch" "v1.5.0" "$(next)"
commit_as "fix: typo"
expect "a later fix does not lower the bump" "v1.5.0" "$(next)"
commit_as "refactor(api)!: rename the list routes"
expect "type! is a major bump" "v2.0.0" "$(next)"

new_repo
commit_as "feat: first"
git -C "$work/repo" tag v1.9.0
git -C "$work/repo" tag v1.10.0
git -C "$work/repo" tag v2.0.0-rc1
commit_as "$(printf 'fix: change a default\n\nBREAKING CHANGE: the default moved')"
expect "BREAKING CHANGE footer is major and versions sort numerically" "v2.0.0" "$(next)"
expect "an explicit REF is honoured" "" "$(next v1.10.0)"

[[ "$failures" -eq 0 ]] || exit 1
echo "next-version tests passed"
