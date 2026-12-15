#!/usr/bin/env bash
# Prints the next release tag (vMAJOR.MINOR.PATCH) from the conventional commits since the newest release tag.
#
#   next-version.sh [-n] [-v] [REF]   REF defaults to HEAD
#
# A breaking change (`type!:` or a BREAKING CHANGE footer) raises the major version, `feat` the minor version,
# and any other commit the patch version, except docs/test/ci/style/chore commits, which do not make a release
# on their own. Prints nothing when REF has nothing to release or is already the newest release tag.
#   -n, --dry-run   accepted for consistency; this script never changes anything
#   -v, --verbose   explain the decision on stderr (repeat for more detail)
#   -h, --help      this help

set -euo pipefail

VERBOSE=0
REF=HEAD
NO_RELEASE_TYPES='docs|test|ci|style|chore'
RELEASE_TAG_GLOB='v[0-9]*.[0-9]*.[0-9]*'
RELEASE_TAG_PATTERN='^v[0-9]+\.[0-9]+\.[0-9]+$'

usage() {
  sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'
}

vlog() {
  if ((VERBOSE >= 1)); then
    echo "next-version: $*" >&2
  fi
}

parse_args() {
  while (($#)); do
    case "$1" in
      -n | --dry-run) shift ;;
      -v | --verbose) VERBOSE=$((VERBOSE + 1)); shift ;;
      -vv) VERBOSE=$((VERBOSE + 2)); shift ;;
      --verbose=*) VERBOSE="${1#--verbose=}"; shift ;;
      -h | --help) usage; exit 0 ;;
      -*) usage >&2; exit 1 ;;
      *) REF="$1"; shift ;;
    esac
  done
}

latest_release_tag() {
  git tag --list "$RELEASE_TAG_GLOB" --merged "$REF" --sort=-v:refname | grep -E -m1 "$RELEASE_TAG_PATTERN" || true
}

# Prints major, minor or patch for one commit message, or nothing when it is not releasable.
commit_bump() {
  local message="$1" subject
  subject="${message%%$'\n'*}"
  if [[ "$subject" =~ ^[a-z]+(\([^\)]*\))?!: ]] || grep -q -E '^BREAKING[ -]CHANGE:' <<<"$message"; then
    echo major
  elif [[ "$subject" =~ ^feat(\([^\)]*\))?: ]]; then
    echo minor
  elif [[ "$subject" =~ ^($NO_RELEASE_TYPES)(\([^\)]*\))?: ]]; then
    return 0
  else
    echo patch
  fi
}

highest_bump() {
  local bump best=none
  while read -r bump; do
    case "$bump" in
      major) best=major ;;
      minor) [[ "$best" == major ]] || best=minor ;;
      patch) [[ "$best" != none ]] || best="patch" ;;
    esac
  done
  [[ "$best" == none ]] || echo "$best"
}

bump_version() {
  local version="${1#v}" bump="$2" major minor patch
  IFS=. read -r major minor patch <<<"$version"
  case "$bump" in
    major) echo "v$((major + 1)).0.0" ;;
    minor) echo "v$major.$((minor + 1)).0" ;;
    patch) echo "v$major.$minor.$((patch + 1))" ;;
  esac
}

next_version() {
  local last range message bump
  last="$(latest_release_tag)"
  if [[ -n "$last" && "$(git rev-parse "$last^{commit}")" == "$(git rev-parse "$REF^{commit}")" ]]; then
    vlog "$REF is already $last"
    return 0
  fi
  range="${last:+$last..}$REF"
  vlog "commits in $range"
  bump="$(
    git log --format='%B%x1e' "$range" | while IFS= read -r -d $'\x1e' message; do
      message="${message#$'\n'}"
      [[ -n "$message" ]] && commit_bump "$message"
    done | highest_bump
  )"
  if [[ -z "$bump" ]]; then
    vlog "nothing releasable since ${last:-the start}"
    return 0
  fi
  vlog "$bump bump from ${last:-v0.0.0}"
  bump_version "${last:-v0.0.0}" "$bump"
}

main() {
  parse_args "$@"
  next_version
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  main "$@"
fi
