# Branches, releases and deploys

| Branch | Purpose |
| --- | --- |
| `develop` | integration branch: day-to-day work and feature branches merge here; CI runs on every push and pull request |
| `main` | released state: only updated by merging `develop` (or a `hotfix/*` branch); every merge that passes CI becomes a release |

## Flow

1. Work on `develop` (or a feature branch merged into it). Use conventional commits: `feat(scope): ...`,
   `fix(scope): ...`.
2. Open a pull request `develop` → `main` when you want to ship.
3. When CI passes on `main`, the **Release** workflow (`.github/workflows/release.yml`) runs
   `deploy/release/next-version.sh`, tags the commit `vMAJOR.MINOR.PATCH` and publishes a GitHub Release with
   generated notes.
4. The Proxmox container checks for new releases every 10 minutes and deploys the newest one
   (see [PROXMOX.md](PROXMOX.md)). A deploy builds beside the live copy, runs forward-only migrations after a
   database dump and swaps back if the new build is not healthy.

## Version numbers

Taken from the commits since the newest `vMAJOR.MINOR.PATCH` tag:

| Commit | Bump |
| --- | --- |
| `type!:` or a `BREAKING CHANGE:` footer | major |
| `feat:` | minor |
| `fix:`, `perf:`, `refactor:`, `build:`, or no conventional prefix | patch |
| only `docs:`, `test:`, `ci:`, `style:`, `chore:` | no release |

`deploy/release/next-version.sh -v` previews the next version locally. Run the **Release** workflow from the
Actions tab to retry a release that failed to publish.

## Hotfixes

Branch `hotfix/NAME` from `main`, merge it into `main` by pull request (CI runs for `hotfix/*` pull requests), then
merge `main` back into `develop`.

## Deploy channel

The container follows the channel it was last told to: `update --release --auto-update` once makes it follow
releases and deploy them automatically. `update --branch develop --auto-update` would instead follow `develop`
(for a test container). A release that fails to build or start is recorded and not retried by the timer; fix it
with a newer release, or run `update --force` by hand.

## One-time repository setup

Not done by the workflows (they cannot change repository settings):

- Create `develop` and consider making it the default branch, so pull requests target it.
- Protect `main`: require pull requests and the CI/CD Pipeline checks.
- Actions → General → Workflow permissions: allow workflows to create releases (read and write), or keep the
  `permissions: contents: write` already set in `release.yml`.
