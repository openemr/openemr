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
  `is_default_flex: false`. **`php_versions` is the intersection of master's
  currently-supported PHP range and the versions Alpine actually packages for
  this minor** (see calibration section — a new Alpine may not have the
  just-GA PHP yet). The "keep a PHP version after master drops it" rule is
  backward-looking for already-pinned `rel-*` branches; a new Alpine line
  has no `rel-*` pinning it yet, so there's no legacy to preserve.
  `php_default` must be one of the versions listed in `php_versions` — the
  shared build gates the `flex-3.<XX>` and `flex` alias tags on it.

- `.github/workflows/docker-test-flex-3<XX>.yml` — calls `docker-test-core.yml`,
  path-filtered to `docker/flex` and workflow files, no cron. Builds locally
  with explicit `--build-arg ALPINE_VERSION=3.<XX>`, so the test CI validates
  the build workflow's Alpine pick on the same reviewable change.

  When copying from an existing `docker-test-flex-3<old>.yml`, replace both
  self-path entries in the `paths:` lists (push + pull_request) with the new
  filename, and keep `alpine_version` and `php_versions` matched between the
  new build and test workflow files. A stale self-path makes the new test
  workflow not fire on PRs that only touch it; a drift between the two
  matrices lets PR CI pass without testing what gets published.

- `docker/flex/Dockerfile` — bump `ARG ALPINE_VERSION=` to the new Alpine.
  This is a CI-coverage knob, not a "promote to default" semantic: the
  publishing workflows always pass `--build-arg ALPINE_VERSION=…` from their
  matrix, so the flex Dockerfile's ARG default never decides what gets
  published. It *does* decide what the Functionality flex lane in
  `docker-test-container-functionality.yml` builds against, because
  `test_suite.sh` calls plain `docker build CONTEXT` with no `--build-arg`.
  Bumping this in PR 1 wires the Functionality flex lane up to exercise the
  new Alpine immediately; omit it and that lane silently keeps testing the
  old Alpine until a follow-up PR. Also update `ARG PHP_VERSION=` if the
  new Alpine no longer packages the previous default — the Functionality
  lane passes no `--build-arg` for PHP either, so a mismatch between the
  default pair and Alpine's package set fails the lane at `apk add`.
  `docker/release/Dockerfile` and `docker/binary/Dockerfile` stay unchanged
  in PR 1 — for those, the ARG default *is* authoritative for what ships,
  so bumping them is PR 2's cutover.

- Flex PHP prerequisites — if `php_versions` includes a PHP minor flex
  hasn't previously built, add both a new arm in `docker/flex/Dockerfile`'s
  minimum-patch `case` block (e.g. `8.6) php_min_version=8.6.0 ;;` — the
  `*)` branch exits 1) and a `docker/flex/configs/php<X>/php.ini` file
  (the Dockerfile has a per-PHP `COPY` for it; the build fails if the
  directory is missing). Default `<patch>` to `0` when adding the arm;
  the floor is reactive, not a proactive audit. The existing specific-patch
  arms (`8.4.27`, `8.5.12`, …) are there because a specific bad PHP report
  later required that patch to be present — a maintainer bumped the arm
  then, after confirming Alpine had packaged the patch. Leave those alone
  when adding a new arm. Nightly flex builds stay red until both the arm
  and the `php.ini` are in place. These flex-specific prerequisites live
  here, not in the sidecar track that
  [php-version-support.md](php-version-support.md) covers.

#### Between PRs — manual dispatch

After PR 1 merges, manually `workflow_dispatch` the new `docker-build-3<XX>.yml`
to publish images to Docker Hub immediately. Fast (~2 min, single-arch).

**Verify every expected tag landed before opening PR 2.** One matrix leg
can fail silently while others succeed, leaving the default alias
(`flex-3.<XX>`) or a per-PHP tag missing:

```bash
expected=$(printf 'flex-3.<XX>-php-%s\n' <Y1> <Y2>; echo 'flex-3.<XX>')
curl -fsSL "https://registry.hub.docker.com/v2/repositories/openemr/openemr/tags?name=flex-3.<XX>" \
  | jq -r '.results[].name' | sort > /tmp/got
missing=$(comm -23 <(echo "${expected}" | sort) /tmp/got)
[[ -z "$missing" ]] || { echo "Missing expected tags:"; echo "$missing"; }
```

Any missing line means a leg failed — fix and re-dispatch, don't open PR 2
yet. (Uses `comm -23` rather than symmetric `diff` so stale tags from an
earlier dispatch — e.g. a PHP minor that's since been dropped from
`php_versions` but still exists on Docker Hub — don't false-positive as
failed legs.)

Cadence between PR 1 and PR 2 is flexible — open PR 2 as soon as the new
tags are all up, unless there's a reason to let additional `docker/flex/**`
PRs accumulate test runs against the new Alpine first.

#### PR 2 — promote to default

- Flip `is_default_flex`: new Alpine's workflow `true`, previous default's
  `false`. Move the `THIS ALPINE … IS TAGGED AS …flex` header comment between
  the two workflow files.
- Bump `ARG ALPINE_VERSION` in `docker/release/Dockerfile`,
  `docker/binary/Dockerfile`, and `docker/binary/README.md`'s default
  reference. Release branches keep the Alpine they were cut with; this is a
  master-only flip.
- Rotate version-specific flex pins across every compose file that carries
  them. Enumerate **all** such pins, not just the immediate prior Alpine
  line — an earlier adoption may have grounded a pin on an older Alpine
  when the then-current one didn't package that PHP, and today's new Alpine
  may finally be able to replace it:

  ```bash
  grep -rlnE 'openemr/openemr:flex-3\.[0-9]+-php-[0-9.]+@sha256:' --include='*.yml'
  ```

  For each pin found: if its `<Y>` is in the new Alpine's `php_versions`,
  rotate to `flex-3.<new>-php-<Y>@sha256:…`. If `<Y>` isn't in the new
  Alpine's package set (and master still supports it), leave the pin on
  whatever Alpine it's grounded on — there's no `flex-3.<new>-php-<Y>` tag
  to rotate to. Applies to `docker/development-insane/docker-compose.yml`
  and `ci/apache_*/docker-compose.yml`.

  The easy-dev stacks (`docker/development-easy*`) pin the bare `flex` tag
  digest-pinned; dependabot's `openemr-images` group + cooldown exemption
  rotates those automatically on the next scan — provided the bare `flex`
  tag has actually moved to the new Alpine's digest first. The between-PRs
  dispatch published everything *except* `flex` (that tag only publishes
  when `IS_DEFAULT_FLEX=true`, and the flip happens in PR 2 itself).
  Merging PR 2 doesn't trigger a build either. So after PR 2 merges,
  manually `workflow_dispatch` the new `docker-build-3<XX>.yml` again —
  now its on-disk state has `is_default_flex: true`, so this run
  publishes the bare `flex` tag with the new Alpine's digest. Without
  that second dispatch, the easy-dev rotation waits for the next
  scheduled nightly cron.
- Update `CONTRIBUTING.md` PHP-swap examples to reference the appropriate
  newest Alpine per PHP version: the new Alpine for PHP versions it
  packages, the most-recent prior Alpine for ones it doesn't. Add the new
  line to `docker/README.md`'s flex tag enumeration.

Fetch new digests for the rotation:

```bash
for tag in flex-3.<XX>-php-<Y1> flex-3.<XX>-php-<Y2>; do
  digest=$(curl -fsSL "https://registry.hub.docker.com/v2/repositories/openemr/openemr/tags/${tag}" \
           | jq -er '.digest // (.images[0].digest)')
  echo "${tag}  ${digest}"
done
```

`curl -f` exits nonzero on HTTP errors and `jq -e` on null results — a
typo'd tag or 404 fails loudly instead of yielding a literal `null` pin
that would silently break the compose files it's dropped into.

PR 2's `docker/release/**` and `docker/binary/**` edits fire two
path-filtered workflows that actually build and run the images at the new
Alpine — the real safety net that justifies the flexible between-PRs
cadence:

- `Docker release test` (`docker-test-release.yml`) — production-mode
  test suite against a locally-built docker/release
- `Container Functionality (release, binary, flex)`
  (`docker-test-container-functionality.yml`) — runs
  `container_benchmarking/test_suite.sh` against all three variants.
  Covers release and binary at the new Alpine via PR 2's ARG bumps;
  covers flex at the new Alpine only because PR 1 already bumped
  `docker/flex/Dockerfile`'s ARG default (that workflow builds flex
  with no `--build-arg`).

Two other workflows also fire on the PR but don't validate the Alpine
runtime — don't rely on them for Alpine-regression signal:

- `Docker test bats` (`docker-test-bats.yml`) — host-side BATS scripts
  that assert structural properties of the Dockerfiles and
  `/root/devtools` (e.g. "flex Dockerfile contains `FROM alpine`",
  "devtools exits 0 under stubs"). Does not run anything inside the
  image.
- `binary-image` (job in `updatecli-docker-pins.yml`) — resolves the
  openemr-static-binary-forge pin. Does not build or test the binary
  image.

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

### Edge PHP tracking (flex-edge)

`flex-edge` builds `FROM alpine:edge` on a separate nightly cron
(`docker-build-edge.yml`). It's the one `flex-*` image that gets a new PHP
minor on the Alpine side without waiting for a stable Alpine release —
but its `php_versions` matrix still has to be bumped by hand, and only
when the PHP minor is actually reachable from an `alpine:edge` build.

**Trigger: a PHP minor migrates from Alpine edge/testing to edge/community.**
Upstream Alpine typically publishes a new PHP minor to edge/testing first
(the staging area, not enabled on `alpine:edge` by default) and promotes
to edge/community once it passes Alpine's own validation.
`alpine:edge`'s default `/etc/apk/repositories` lists only `main` and
`community`, so a PHP minor living only in `testing` is unreachable from
`FROM alpine:edge` + `apk add php<XY>-*`. Check end-to-end:

```bash
docker run --rm alpine:edge apk add --simulate --no-cache \
  php<XY> php<XY>-apache2 \
  php<XY>-pecl-apcu php<XY>-pecl-imagick php<XY>-pecl-redis
```

Exit 0 = the base + the pecls flex installs all resolve, flex-edge build
should succeed. Non-zero = at least one still in testing. Covers only the
packages most likely to lag the base promotion (pecls are maintained
separately in Alpine aports); if the base + these three pecls resolve,
lesser-risky subpackages like `-mysqli` or `-openssl` almost certainly
do too.

**Single PR**, not two:

- Add the PHP minor to `.github/workflows/docker-build-edge.yml`'s
  `php_versions` and to `.github/workflows/docker-test-flex-edge.yml`'s
  `php_versions` — keep the two matched. Consider bumping
  `docker-build-edge.yml`'s `php_default` to the new PHP: `flex-edge`
  tracks the freshest supported stack, so the newest PHP minor is a
  natural default.
- Flex PHP prerequisites (same as the stable Alpine-add flow): if the
  new PHP minor isn't already built by flex, add a new arm in
  `docker/flex/Dockerfile`'s minimum-patch `case` block (default
  `.0`, reactive floor — same rule as elsewhere) and a
  `docker/flex/configs/php<X>/php.ini` file.
- Authoritative local verification (after the above edits): build flex
  end-to-end against edge + the new PHP, mirroring what
  `docker-build-flex-core.yml` does on the publishing path:

  ```bash
  docker build --no-cache \
    --build-arg ALPINE_VERSION=edge --build-arg PHP_VERSION=<X.Y> \
    docker/flex
  ```

  Must happen *after* the case arm and `php.ini` exist in the tree —
  the Dockerfile's `case` block exits 1 on unknown PHP, so running
  this before the prerequisites would fail at the case step rather
  than at `apk add` and give a false "still blocked" signal.
  `--no-cache` matches the publishing workflow's `no-cache: true` so
  a stale layer from an earlier attempt can't mask the current state.

**After merge: manual dispatch.** Same reasoning as the between-PRs
dispatch for stable Alpines — merging doesn't trigger a build, and the
next scheduled nightly cron may be hours away. Dispatch
`docker-build-edge.yml` to publish `openemr/openemr:flex-edge-php-<X.Y>`
and refresh the bare `flex-edge` tag's digest.

**Consumer scope: one file.** `docker/development-insane/docker-compose.yml`
is the only `image:` pin of `openemr/openemr:flex-edge@sha256:*` (two
services: `openemr-edge` + `openemr-edge-redis`). Dependabot's
`openemr-images` group + cooldown exemption rotates those pins on its
next scan after the new digest lands on Docker Hub — no manual rotation.
Everything else matching `flex-edge` in the tree is docs, dockerhub
templates, or the workflows themselves.

## Keeping older Alpines alive

The "Not touched" principle from PHP drops applies symmetrically here: don't
delete `docker-build-3<old>.yml` / `docker-test-flex-3<old>.yml` just because
a newer Alpine is now default. Two groups of consumers still depend on the
older Alpine lines:

- **Release branches.** `rel-<NNN>` branches build against whichever Alpine
  was current at their release, and those workflows are the authoritative
  source for their flex images.
- **Master's CI and dev stacks, for PHP minors the current Alpine doesn't
  package.** When master still supports a PHP minor the current Alpine has
  dropped, `ci/apache_<Y>_*`, the per-PHP services in
  `docker/development-insane/`, and `CONTRIBUTING.md`'s PHP-swap guidance all
  pin `flex-3.<prior>-php-<Y>` instead. Those pins have nowhere else to
  resolve until master itself drops that PHP minor.

Alpine retirement therefore waits on both groups: the rel-* branches must
have moved on, and master's own consumers must have no PHP-minor pins
grounded in that Alpine line. Alpine retirement is a separate, later
decision tied to Alpine's own EOL schedule, not tied to adopting the next
version.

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
