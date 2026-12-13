#!/usr/bin/env bash
#
# Check that a release Docker image ships what the release tarball ships:
# the tree `git archive` exports, with none of the files .gitattributes
# marks export-ignore.
#
# The list of files that must be absent is not hard-coded. The script clones
# the source ref the image was built from and takes every tracked file that
# `git archive HEAD` leaves out, so a new export-ignore rule is covered the
# day it lands. Each of those paths is then probed inside the image.
#
# Called from:
#   .github/workflows/docker-test-core.yml     (BUILD_CONTEXT set: builds the
#                                                final stage, then checks it)
#   .github/workflows/docker-build-release.yml (checks each pushed per-arch
#                                                image before any user-facing
#                                                tag points at it)
#
# Branches cut before the release Dockerfile gained its `test` stage still
# ship their tests, and they publish from their own Dockerfile. Only the
# branches in LEGACY_BRANCHES may skip, and only while their Dockerfile has
# no `test` stage. Every other branch, master included, fails when the stage
# is missing, so renaming or dropping it cannot turn the check off quietly.
#
# Inputs (env)
#   BRANCH          required. The branch whose Dockerfile built the image.
#   IMAGE           required. Image ref to check. Pulled if not present.
#   SOURCE_REPO     git URL the image's source was cloned from
#                   (default https://github.com/openemr/openemr.git)
#   SOURCE_REF      branch, tag or SHA the image was built from. Defaults to the
#                   Dockerfile's `ARG OPENEMR_VERSION=` value.
#   DOCKERFILE      default docker/release/Dockerfile
#   BUILD_CONTEXT   optional. When set, `docker build --target final` from
#                   this context and tag it IMAGE before checking.
#
# Exit codes
#   0   the image passed, or a legacy branch skipped
#   1   the image ships an export-ignored file or misses a shipped path,
#       a non-legacy branch has no test stage, an input is missing, or a
#       sanity guard tripped

set -euo pipefail

LEGACY_BRANCHES=(rel-800 rel-820 rel-830 rel-840 rel-850 rel-860)
WEB_ROOT=/var/www/localhost/htdocs/openemr
# Paths every shipped image must carry; guards against checking an empty
# or wrong tree and passing because nothing is there.
REQUIRED_PATHS=(version.php interface library src sql vendor public)
# Paths export-ignore has covered since before the test stage existed. If
# the computed list lacks them, the clone or the archive went wrong.
SENTINEL_STRIPPED=(tests/bootstrap.php phpunit.xml)
MAX_LISTED=50

fail() {
    echo "::error::$*"
    exit 1
}

[[ -n "${BRANCH:-}" ]] || fail "BRANCH is required"
[[ -n "${IMAGE:-}" ]] || fail "IMAGE is required"
DOCKERFILE="${DOCKERFILE:-docker/release/Dockerfile}"
SOURCE_REPO="${SOURCE_REPO:-https://github.com/openemr/openemr.git}"
[[ -f "${DOCKERFILE}" ]] || fail "Dockerfile not found: ${DOCKERFILE}"

is_legacy=false
for legacy in "${LEGACY_BRANCHES[@]}"; do
    [[ "${BRANCH}" == "${legacy}" ]] && is_legacy=true
done

if ! grep -Eqi '^[[:space:]]*FROM[[:space:]]+production[[:space:]]+AS[[:space:]]+test[[:space:]]*$' "${DOCKERFILE}"; then
    if [[ "${is_legacy}" == "true" ]]; then
        echo "::notice::${BRANCH} predates the release Dockerfile's test stage, so its image still ships the test files; skipping the check"
        exit 0
    fi
    fail "${DOCKERFILE} on ${BRANCH} has no 'FROM production AS test' stage. Only ${LEGACY_BRANCHES[*]} may ship test files; restore the stage or this check."
fi

if [[ -z "${SOURCE_REF:-}" ]]; then
    SOURCE_REF=$(sed -n 's/^ARG OPENEMR_VERSION=\(.*\)$/\1/p' "${DOCKERFILE}" | head -n 1)
    [[ -n "${SOURCE_REF}" ]] || fail "SOURCE_REF is unset and ${DOCKERFILE} has no ARG OPENEMR_VERSION default"
fi

if [[ -n "${BUILD_CONTEXT:-}" ]]; then
    docker build --target final --tag "${IMAGE}" "${BUILD_CONTEXT}"
fi
if ! docker image inspect "${IMAGE}" >/dev/null 2>&1; then
    docker pull "${IMAGE}" >/dev/null
fi

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

# fetch, not clone --branch: SOURCE_REF may be a branch, a tag or a SHA
# (release-targets.yml allows all three for openemr_version_ref).
git init --quiet "${work}/src"
git -C "${work}/src" fetch --quiet --depth 1 "${SOURCE_REPO}" "${SOURCE_REF}"
git -C "${work}/src" checkout --quiet FETCH_HEAD
# Both lists name paths unquoted (core.quotePath=false, and find prints raw
# names), so a non-ASCII file name compares equal on both sides.
git -C "${work}/src" -c core.quotePath=false ls-tree -r --name-only HEAD | LC_ALL=C sort -u > "${work}/tracked"
mkdir "${work}/archive"
git -C "${work}/src" archive HEAD | tar -x -C "${work}/archive"
(cd "${work}/archive" && find . \( -type f -o -type l \) | sed 's|^\./||') | LC_ALL=C sort -u > "${work}/archived"
LC_ALL=C comm -23 "${work}/tracked" "${work}/archived" > "${work}/stripped"

grep -qx 'version.php' "${work}/archived" \
    || fail "git archive of ${SOURCE_REF} has no version.php; the archive listing is wrong"
for sentinel in "${SENTINEL_STRIPPED[@]}"; do
    grep -qxF "${sentinel}" "${work}/stripped" \
        || fail "${sentinel} is not among the export-ignored files of ${SOURCE_REF}; the computed list is wrong"
done

# Probe inside the image. Paths go in on stdin, one per line; the container
# prints the ones that exist. A failed cd exits 3 so it cannot pass as
# "nothing found".
probe() {
    local mode="$1"
    docker run --rm -i --entrypoint sh "${IMAGE}" -c '
        cd "$1" || exit 3
        while IFS= read -r p; do
            if [ -e "$p" ] || [ -L "$p" ]; then
                [ "$2" = present ] && printf "%s\n" "$p"
            else
                [ "$2" = missing ] && printf "%s\n" "$p"
            fi
        done
        exit 0
    ' sh "${WEB_ROOT}" "${mode}"
}

status=0

printf '%s\n' "${REQUIRED_PATHS[@]}" | probe missing > "${work}/missing"
if [[ -s "${work}/missing" ]]; then
    while IFS= read -r p; do
        echo "::error::${IMAGE} is missing ${p}, which every shipped image carries"
    done < "${work}/missing"
    status=1
fi

probe present < "${work}/stripped" > "${work}/leaked"
if [[ -s "${work}/leaked" ]]; then
    leaked_count=$(wc -l < "${work}/leaked" | tr -d ' ')
    echo "::error::${IMAGE} ships ${leaked_count} file(s) that .gitattributes marks export-ignore at ${SOURCE_REF}"
    head -n "${MAX_LISTED}" "${work}/leaked" | sed 's/^/  /'
    if (( leaked_count > MAX_LISTED )); then
        echo "  ... and $((leaked_count - MAX_LISTED)) more"
    fi
    status=1
fi

if (( status == 0 )); then
    stripped_count=$(wc -l < "${work}/stripped" | tr -d ' ')
    echo "✓ ${IMAGE} carries the shipped tree and none of the ${stripped_count} export-ignored files of ${SOURCE_REF}"
fi
exit "${status}"
