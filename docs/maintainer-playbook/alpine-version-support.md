# Alpine Version Support

**Status:** Living document — covers adopting new Alpine Linux versions as
upstream releases them.
**Hub:** [`README.md`](README.md)

---

## When to add a new Alpine version

**Cadence:** Alpine Linux ships a new minor (3.XX) roughly every 6 months, in
May and November.

Upstream publishes the schedule at <https://alpinelinux.org/releases/>. Check
it when deciding whether an adoption pass is due.

Each new Alpine minor reaches an EOL after ~2 years of support. Keep the
most-recent Alpine as the default flex image; keep the previous one or two
Alpines built in parallel for release-branch maintenance.

## Alpine ↔ PHP calibration

PHP's release cadence is yearly (November GA), Alpine's is twice yearly (May +
November). A November Alpine *may* ship the just-released PHP minor, but
packaging can lag; a May Alpine typically inherits the previous November's PHP
set. Verify what's actually packaged before setting `php_versions`:

```
https://pkgs.alpinelinux.org/packages?name=php*&branch=v3.<XX>&repo=community
```

If the new Alpine lags the just-GA PHP minor, the sidecar track (see
[php-version-support.md](php-version-support.md)) advances independently;
the Alpine track catches up on a later Alpine or once `php*` migrates from
edge/testing to community. Keep as separate PRs.

---

## Reference PRs

Read these end-to-end before executing. They're the surface map.

### Alpine add — PR 1 (build + test), then PR 2 (promote)

Surface map: [#13656](https://github.com/openemr/openemr/pull/13656),
[#13657](https://github.com/openemr/openemr/pull/13657),
[#13658](https://github.com/openemr/openemr/pull/13658) (Alpine 3.24 adoption,
split across three PRs). Current pattern is two PRs — the build + test
workflows combine into one PR because the test workflow builds locally and
doesn't depend on the publishing path.

#### PR 1 — build workflow + test workflow + flex Dockerfile ARG

- `.github/workflows/docker-build-3<XX>.yml` — calls
  `docker-build-flex-core.yml` nightly, publishes images to Docker Hub.
  `is_default_flex: false`. **`php_versions` is master's currently-supported
  range only**, not Alpine's full `php*` set. The "keep a PHP version after
  master drops it" rule is backward-looking for already-pinned `rel-*`
  branches; a new Alpine line has no `rel-*` pinning it yet, so there's no
  legacy to preserve.

- `.github/workflows/docker-test-flex-3<XX>.yml` — calls `docker-test-core.yml`,
  path-filtered to `docker/flex` and workflow files, no cron. Builds locally
  with explicit `--build-arg ALPINE_VERSION=3.<XX>`, so the stage-2 test CI
  validates the stage-1 Alpine pick on the same reviewable change.

- `docker/flex/Dockerfile` — bump `ARG ALPINE_VERSION=` to the new Alpine.
  This is a CI-coverage knob, not a "promote to default" semantic: the
  publishing workflows always pass `--build-arg ALPINE_VERSION=…` from their
  matrix, so the flex Dockerfile's ARG default never decides what gets
  published. It *does* decide what the Functionality flex lane in
  `docker-test-container-functionality.yml` builds against, because
  `test_suite.sh` calls plain `docker build CONTEXT` with no `--build-arg`.
  Bumping this in PR 1 wires the Functionality flex lane up to exercise the
  new Alpine immediately; omit it and that lane silently keeps testing the
  old Alpine until a follow-up PR. `docker/release/Dockerfile` and
  `docker/binary/Dockerfile` stay unchanged in PR 1 — for those, the ARG
  default *is* authoritative for what ships, so bumping them is PR 2's
  cutover.

#### Between PRs — manual dispatch

After PR 1 merges, manually `workflow_dispatch` the new `docker-build-3<XX>.yml`
to publish images to Docker Hub immediately. Fast (~2 min, single-arch).
Verify the new tags landed:

```bash
curl -s "https://registry.hub.docker.com/v2/repositories/openemr/openemr/tags?name=flex-3.<XX>" \
  | jq -r '.results[] | "\(.name)\t\(.last_updated)"'
```

Cadence between PR 1 and PR 2 is flexible — open PR 2 as soon as the new tags
are up, unless there's a reason to let additional `docker/flex/**` PRs
accumulate test runs against the new Alpine first.

#### PR 2 — promote to default

- Flip `is_default_flex`: new Alpine's workflow `true`, previous default's
  `false`. Move the `THIS ALPINE … IS TAGGED AS …flex` header comment between
  the two workflow files.
- Bump `ARG ALPINE_VERSION` in `docker/release/Dockerfile`,
  `docker/binary/Dockerfile`, and `docker/binary/README.md`'s default
  reference. Release branches keep the Alpine they were cut with; this is a
  master-only flip.
- Rotate `openemr/openemr:flex-3.<old>-php-<Y>@sha256:*` pins to the new
  Alpine's digests across every compose file that pins a version-specific
  flex tag (`docker/development-insane/docker-compose.yml` and
  `ci/apache_*/docker-compose.yml`). `grep -rln 'flex-3.<old>-php-' --include='*.yml'`
  enumerates. The easy-dev stacks (`docker/development-easy*`) pin the bare
  `flex` tag digest-pinned; dependabot's `openemr-images` group + cooldown
  exemption rotates those automatically on the next scan — no manual action.
- Update `CONTRIBUTING.md` PHP-swap examples. Add the new line to
  `docker/README.md`'s flex tag enumeration.

Fetch new digests for the rotation:

```bash
for tag in flex-3.<XX>-php-<Y1> flex-3.<XX>-php-<Y2>; do
  digest=$(curl -s "https://registry.hub.docker.com/v2/repositories/openemr/openemr/tags/${tag}" \
           | jq -r '.digest // (.images[0].digest)')
  echo "${tag}  ${digest}"
done
```

PR 2's `docker/release/**` and `docker/binary/**` edits fire these
path-filtered workflows on the PR, which validate the new Alpine against the
production Dockerfiles — the real safety net that justifies the flexible
between-PRs cadence:

- `Docker release test` (`docker-test-release.yml`)
- `Container Functionality (release, binary, flex)` (`docker-test-container-functionality.yml`)
- `Docker test bats` (`docker-test-bats.yml`)
- `binary-image` — docker/binary against the openemr-static-binary-forge
  release pin

#### updatecli bot PRs — tripwire, not output

The `updatecli-docker-pins.yml` scheduled bot proposes the
`docker/release` + `docker/binary` `ARG ALPINE_VERSION` bump on its own
cadence in an `updatecli/alpine-base` PR. **Treat it as a tripwire, not an
output.** Its arrival means a new Alpine minor is out and the adoption pass
is due. Close it (or let it sit) and fold the two-line ARG bump into PR 2 so
one PR owns the whole cutover. Matters most when a PHP minor moves in the
same window — `docker/release` also carries `ARG PHP_VERSION` and
`ARG PHP_MIN_VERSION`, which need to flip in lockstep with the flex matrix
and the default PHP, not drift across a bot PR and a human PR.

## Keeping older Alpines alive

The "Not touched" principle from PHP drops applies symmetrically here: don't
delete `docker-build-3<old>.yml` / `docker-test-flex-3<old>.yml` just because
a newer Alpine is now default. The release branches (`rel-<NNN>`) build against
whichever Alpine was current at their release, and those workflows are the
authoritative source for their flex images. Alpine retirement is a separate,
later decision tied to Alpine's own EOL schedule, not tied to adopting the
next version.

### Caveat: Alpine `community` package shelf-life

Alpine distinguishes two package repositories: `main` is supported for the
full ~2-year branch lifetime; `community` is supported only until the *next*
stable release (~6 months). **PHP lives in `community`.** The moment Alpine
3.<N+1> ships, Alpine 3.<N>'s `community/php*` packages stop getting upstream
security fixes — well before the 3.<N> branch itself EOLs.

Impact: retaining an older Alpine line for release-branch maintenance (e.g.
`rel-830` on Alpine 3.23 after 3.24 ships) means that release branch's PHP
packages are already past upstream security support. Factor that into
release-branch maintenance decisions — the `rel-<NNN>` branch should move
off an Alpine line sooner than the branch EOL suggests, or accept running on
unpatched PHP for the gap.
