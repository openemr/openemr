#!/usr/bin/env bash
#
# Check that a release Docker image ships what the release tarball ships:
# every file `git archive` exports, and none of the files or directories
# .gitattributes marks export-ignore.
#
# Nothing is hard-coded. The image records the commit its source came from
# in /root/openemr-source-commit (docker/release/Dockerfile). The script
# fetches that exact commit and computes, with git itself:
#   archived   every file `git archive HEAD` exports; each must be in the image
#   stripped   every tracked file it leaves out; none may be in the image
#   stripped directories, the top-most tracked directories with no archived
#              file under them (tests/, tools/, docker/release/, ...); none
#              may exist, so an untracked or generated file inside one is
#              caught too
# A new export-ignore rule is covered the day it lands.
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
#   SOURCE_REPO     git URL to fetch the recorded commit from
#                   (default https://github.com/openemr/openemr.git)
#   DOCKERFILE      default docker/release/Dockerfile
#   BUILD_CONTEXT   optional. When set, `docker build --target final` from
#                   this context and tag it IMAGE before checking.
#
# Exit codes
#   0   the image passed, or a legacy branch skipped
#   1   the image ships an export-ignored path or misses a shipped one, it
#       records no source commit, a non-legacy branch has no test stage, an
#       input is missing, or a sanity guard tripped

set -euo pipefail

LEGACY_BRANCHES=(rel-800 rel-820 rel-830 rel-840 rel-850 rel-860)
WEB_ROOT=/var/www/localhost/htdocs/openemr
COMMIT_FILE=/root/openemr-source-commit
# Build outputs the archive doesn't contain but every shipped image must.
REQUIRED_BUILD_PATHS=(vendor/autoload.php public)
# Paths export-ignore has covered since before the test stage existed. If
# the computed lists lack them, the fetch or the archive went wrong.
SENTINEL_STRIPPED=(tests/bootstrap.php phpunit.xml)
SENTINEL_STRIPPED_DIRS=(tests)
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

if [[ -n "${BUILD_CONTEXT:-}" ]]; then
    docker build --target final --tag "${IMAGE}" "${BUILD_CONTEXT}"
fi
if ! docker image inspect "${IMAGE}" >/dev/null 2>&1; then
    docker pull "${IMAGE}" >/dev/null
fi

commit=$(docker run --rm --entrypoint cat "${IMAGE}" "${COMMIT_FILE}") \
    || fail "${IMAGE} has no ${COMMIT_FILE}; the release Dockerfile must record the commit its source came from"
[[ "${commit}" =~ ^[0-9a-f]{40}$ ]] \
    || fail "${IMAGE}'s ${COMMIT_FILE} holds '${commit}', not a commit SHA"

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

git init --quiet "${work}/src"
git -C "${work}/src" fetch --quiet --depth 1 "${SOURCE_REPO}" "${commit}"
git -C "${work}/src" checkout --quiet FETCH_HEAD

# Both lists name paths unquoted (core.quotePath=false, and find prints raw
# names), so a non-ASCII file name compares equal on both sides.
git -C "${work}/src" -c core.quotePath=false ls-tree -r --name-only HEAD | LC_ALL=C sort -u > "${work}/tracked"
mkdir "${work}/archive"
git -C "${work}/src" archive HEAD | tar -x -C "${work}/archive"
(cd "${work}/archive" && find . \( -type f -o -type l \) | sed 's|^\./||') | LC_ALL=C sort -u > "${work}/archived"
LC_ALL=C comm -23 "${work}/tracked" "${work}/archived" > "${work}/stripped"

# Every ancestor directory of a list of files.
ancestor_dirs() {
    awk -F/ '{ path = ""; for (i = 1; i < NF; i++) { path = (i == 1 ? $1 : path "/" $i); print path } }' "$1" \
        | LC_ALL=C sort -u
}
ancestor_dirs "${work}/tracked" > "${work}/tracked-dirs"
ancestor_dirs "${work}/archived" > "${work}/archived-dirs"
# Tracked directories with no archived file under them, reduced to the
# top-most: tests/ is listed, tests/Unit/ is not.
LC_ALL=C comm -23 "${work}/tracked-dirs" "${work}/archived-dirs" \
    > "${work}/stripped-dirs-all"
# Keep the ones whose parent is not in the set; those are the top-most.
awk 'NR == FNR { set[$0] = 1; next }
     { parent = $0; sub(/\/[^\/]*$/, "", parent); if (parent == $0 || !(parent in set)) print }' \
    "${work}/stripped-dirs-all" "${work}/stripped-dirs-all" > "${work}/stripped-dirs"

grep -qx 'version.php' "${work}/archived" \
    || fail "git archive of ${commit} has no version.php; the archive listing is wrong"
for sentinel in "${SENTINEL_STRIPPED[@]}"; do
    grep -qxF "${sentinel}" "${work}/stripped" \
        || fail "${sentinel} is not among the export-ignored files of ${commit}; the computed list is wrong"
done
for sentinel in "${SENTINEL_STRIPPED_DIRS[@]}"; do
    grep -qxF "${sentinel}" "${work}/stripped-dirs" \
        || fail "${sentinel}/ is not among the export-ignored directories of ${commit}; the computed list is wrong"
done

# Probe inside the image. Paths go in on stdin, one per line; the container
# prints the ones that are present (mode "present") or absent (mode
# "missing"). A failed cd exits 3 so it cannot pass as "nothing found".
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

# Print a list file under a heading, at most MAX_LISTED lines.
report() {
    local file="$1" heading="$2" count
    count=$(wc -l < "${file}" | tr -d ' ')
    echo "::error::${heading/\{count\}/${count}}"
    head -n "${MAX_LISTED}" "${file}" | sed 's/^/  /'
    if (( count > MAX_LISTED )); then
        echo "  ... and $((count - MAX_LISTED)) more"
    fi
}

status=0

{ cat "${work}/archived"; printf '%s\n' "${REQUIRED_BUILD_PATHS[@]}"; } | probe missing > "${work}/missing"
if [[ -s "${work}/missing" ]]; then
    report "${work}/missing" "${IMAGE} is missing {count} path(s) that the release tarball of ${commit} carries"
    status=1
fi

cat "${work}/stripped-dirs" "${work}/stripped" | probe present > "${work}/leaked"
if [[ -s "${work}/leaked" ]]; then
    report "${work}/leaked" "${IMAGE} ships {count} path(s) that .gitattributes marks export-ignore at ${commit}"
    status=1
fi

if (( status == 0 )); then
    archived_count=$(wc -l < "${work}/archived" | tr -d ' ')
    stripped_count=$(wc -l < "${work}/stripped" | tr -d ' ')
    stripped_dir_count=$(wc -l < "${work}/stripped-dirs" | tr -d ' ')
    echo "✓ ${IMAGE} carries all ${archived_count} archived files of ${commit} and none of its ${stripped_count} export-ignored files or ${stripped_dir_count} export-ignored directories"
fi
exit "${status}"
