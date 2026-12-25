# `.github/scripts/`

Standalone scripts invoked by GitHub Actions workflows. Extracted from
inline workflow `run:` blocks when the logic is complex enough to benefit
from testing or reuse.

## What's here

| Path | Invoked by | Tested by |
|---|---|---|
| [`sync-byte-identical.sh`](sync-byte-identical.sh) | [`.github/workflows/sync-byte-identical.yml`](../workflows/sync-byte-identical.yml) | [`tests/bats/ci-scripts/sync-byte-identical/`](../../tests/bats/ci-scripts/sync-byte-identical/) (BATS, synthetic git repo) |
| [`validate-byte-identical.sh`](validate-byte-identical.sh) | [`.github/workflows/validate-byte-identical.yml`](../workflows/validate-byte-identical.yml) | [`tests/bats/ci-scripts/validate-byte-identical/`](../../tests/bats/ci-scripts/validate-byte-identical/) (BATS, curl mocked via PATH shim) |
| [`dockerhub-delete-tag.sh`](dockerhub-delete-tag.sh) | [`.github/workflows/reusable-docker-publish.yml`](../workflows/reusable-docker-publish.yml) | [`tests/bats/ci-scripts/dockerhub-delete-tag/`](../../tests/bats/ci-scripts/dockerhub-delete-tag/) (BATS, curl mocked via PATH shim) |
| [`mirror-image-to-ghcr.sh`](mirror-image-to-ghcr.sh) | [`.github/actions/mirror-to-ghcr/`](../actions/mirror-to-ghcr/action.yml) | [`tests/bats/ci-scripts/mirror-image-to-ghcr/`](../../tests/bats/ci-scripts/mirror-image-to-ghcr/) (BATS, docker mocked via PATH shim) |
| [`create-release-tag.sh`](create-release-tag.sh) | [`.github/workflows/reusable-publish-release.yml`](../workflows/reusable-publish-release.yml) | [`tests/bats/ci-scripts/create-release-tag/`](../../tests/bats/ci-scripts/create-release-tag/) (BATS, git + gh mocked via PATH shim) |
| [`extract-changelog-section.sh`](extract-changelog-section.sh) | [`.github/workflows/release-amendment.yml`](../workflows/release-amendment.yml) | [`tests/bats/ci-scripts/extract-changelog-section/`](../../tests/bats/ci-scripts/extract-changelog-section/) (BATS, synthetic CHANGELOG fixtures) |
| [`build-release-body.sh`](build-release-body.sh) | [`.github/workflows/release-amendment.yml`](../workflows/release-amendment.yml) | [`tests/bats/ci-scripts/build-release-body/`](../../tests/bats/ci-scripts/build-release-body/) (BATS, byte-size boundaries + anchor-slug variations) |
| [`upgrade-parity.sh`](upgrade-parity.sh) (+ [`upgrade-parity-run.php`](upgrade-parity-run.php)) | [`.github/workflows/upgrade-parity.yml`](../workflows/upgrade-parity.yml) | Runs on itself whenever the workflow, these scripts or [`lib/derive-from-version.sh`](lib/derive-from-version.sh) change; no BATS (needs MySQL and OpenEMR's upgrade service). Exit codes are in the script's header. |
| [`legacy-new-files.sh`](legacy-new-files.sh) | [`.github/workflows/legacy-directories.yml`](../workflows/legacy-directories.yml) | [`tests/bats/ci-scripts/legacy-new-files/`](../../tests/bats/ci-scripts/legacy-new-files/) (BATS, synthetic git repo) |
| [`admin-approval.sh`](admin-approval.sh) | [`.github/actions/admin-approval/`](../actions/admin-approval/action.yml) | [`tests/bats/ci-scripts/admin-approval/`](../../tests/bats/ci-scripts/admin-approval/) (BATS, gh mocked via PATH shim) |
| [`welcome-new-contributors.sh`](welcome-new-contributors.sh) | [`.github/workflows/welcome-new-contributors.yml`](../workflows/welcome-new-contributors.yml) | [`tests/bats/ci-scripts/welcome-new-contributors/`](../../tests/bats/ci-scripts/welcome-new-contributors/) (BATS, gh mocked via PATH shim) |
| [`pr-limit.sh`](pr-limit.sh) | [`.github/workflows/pr-limit.yml`](../workflows/pr-limit.yml) | [`tests/bats/ci-scripts/pr-limit/`](../../tests/bats/ci-scripts/pr-limit/) (BATS, gh mocked via PATH shim) |
| [`coverage-status.sh`](coverage-status.sh) | [`.github/workflows/coverage-status.yml`](../workflows/coverage-status.yml) | [`tests/bats/ci-scripts/coverage-status/`](../../tests/bats/ci-scripts/coverage-status/) (BATS, gh and curl mocked via PATH shim) |

## Running the tests locally

```sh
# From the repo root:
bats tests/bats/ci-scripts/sync-byte-identical/
bats tests/bats/ci-scripts/validate-byte-identical/
```

Requires [BATS](https://github.com/bats-core/bats-core) (v1.13.0 per
repo standard), `bash`, `git`, and
[Mike Farah's `yq`](https://github.com/mikefarah/yq) on PATH.

CI installs BATS via [`.github/workflows/test-byte-identical-scripts.yml`](../workflows/test-byte-identical-scripts.yml)
using the same pattern as the existing
[`docker-test-bats.yml`](../workflows/docker-test-bats.yml).

## Conventions for new scripts

When extracting another workflow's bash into a script here:

1. Put the script at `.github/scripts/<name>.sh`. Make it executable
   (`chmod +x`).
2. Use `set -euo pipefail` at the top.
3. Read inputs from positional args or env vars; don't bake in any
   workflow-specific paths.
4. Emit `::error::` / `::warning::` annotations only when
   `$GITHUB_ACTIONS == 'true'`; fall back to plain stderr otherwise so
   the BATS output stays readable.
5. Write structured outputs to files in `$OUTPUT_DIR` (default a fresh
   temp dir) rather than just stdout, so tests can assert on them
   precisely.
6. Add tests at `tests/bats/ci-scripts/<name>/<name>.bats` with a
   sibling `helpers.bash`. Match the pattern of the existing
   [`sync-byte-identical/`](../../tests/bats/ci-scripts/sync-byte-identical/)
   suite.
7. Add a CI workflow that installs BATS and runs the suite on PR
   changes (model after
   [`test-byte-identical-scripts.yml`](../workflows/test-byte-identical-scripts.yml)).
