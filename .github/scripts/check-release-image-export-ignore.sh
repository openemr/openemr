#!/usr/bin/env bash
#
# Check that a shipped Docker image ships what the release tarball ships:
# every file `git archive` exports, and none of the files or directories
# .gitattributes marks export-ignore.
#
# Nothing is hard-coded. The release image records the commit its source
# came from in /root/openemr-source-commit (docker/release/Dockerfile); the
# binary image runs a PHAR built from a release tag, named by SOURCE_REF.
# The script fetches that exact commit and computes, with git itself:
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
#                                                final stage, then checks it;
#                                                release and binary)
#   .github/workflows/docker-build-release.yml (checks each pushed per-arch
#                                                image before any user-facing
#                                                tag points at it)
#
# Releases before FIRST_VERSION_WITH_TEST_STAGE were cut before the
# Dockerfile gained its `test` stage; their images still ship their tests,
# and they build from their own Dockerfile. The version comes from the
# checked-out version.php, not the branch name, so a sync branch, a fork or
# a push event can't misidentify the code. Only an older version may skip,
# and only while its Dockerfile has no `test` stage. Master and every later
# release fail when the stage is missing, so renaming or dropping it cannot
# turn the check off quietly.
#
# Inputs (env)
#   IMAGE           required. Image ref to check. Pulled if not present.
#   SOURCE_REPO     git URL to fetch the recorded commit from
#                   (default https://github.com/openemr/openemr.git)
#   DOCKERFILE      default docker/release/Dockerfile
#   VERSION_FILE    default version.php. The checkout's version, which
#                   decides whether a missing test stage may skip.
#   BUILD_CONTEXT   optional. When set, `docker build --target final` from
#                   this context and tag it IMAGE before checking.
#   SOURCE_REF      optional. The ref the image's code came from (a tag, for
#                   the binary image). When set, the image need not record a
#                   commit; when unset, it must.
#   CHECK_ARCHIVED  default true. false skips "every archived file is in the
#                   image", for the binary image, whose PHAR trims docs and
#                   other files the tarball carries. version.php and the
#                   build outputs are still required, and the export-ignored
#                   paths are still forbidden.
#
# Exit codes
#   0   the image passed, or a release before the test stage skipped
#   1   the image ships an export-ignored path or misses a shipped one, it
#       records no source commit and SOURCE_REF is unset, a release that
#       should have a test stage has none, an input is missing, version.php
#       can't be read, or a sanity guard tripped

set -euo pipefail
shopt -s inherit_errexit

FIRST_VERSION_WITH_TEST_STAGE=8.7.0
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

[[ -n "${IMAGE:-}" ]] || fail "IMAGE is required"
DOCKERFILE="${DOCKERFILE:-docker/release/Dockerfile}"
VERSION_FILE="${VERSION_FILE:-version.php}"
SOURCE_REPO="${SOURCE_REPO:-https://github.com/openemr/openemr.git}"
CHECK_ARCHIVED="${CHECK_ARCHIVED:-true}"
[[ "${CHECK_ARCHIVED}" == "true" || "${CHECK_ARCHIVED}" == "false" ]] \
    || fail "CHECK_ARCHIVED must be true or false, not '${CHECK_ARCHIVED}'"
[[ -f "${DOCKERFILE}" ]] || fail "Dockerfile not found: ${DOCKERFILE}"

[[ -f "${VERSION_FILE}" ]] || fail "version file not found: ${VERSION_FILE}"
# version.php sets each part as: $v_major = '8';
version_part() {
    sed -n "s/^[[:space:]]*\\\$v_$1[[:space:]]*=[[:space:]]*'\\([0-9][0-9]*\\)';.*/\\1/p" "${VERSION_FILE}" | head -n 1
}
major=$(version_part major)
minor=$(version_part minor)
patch=$(version_part patch)
version="${major}.${minor}.${patch}"
[[ "${version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] \
    || fail "cannot read the version from ${VERSION_FILE} (got '${version}')"
oldest=$(printf '%s\n' "${version}" "${FIRST_VERSION_WITH_TEST_STAGE}" | sort -V | head -n 1)
is_legacy=false
if [[ "${version}" != "${FIRST_VERSION_WITH_TEST_STAGE}" && "${oldest}" == "${version}" ]]; then
    is_legacy=true
fi

if ! grep -Eqi '^[[:space:]]*FROM[[:space:]]+[^[:space:]]+[[:space:]]+AS[[:space:]]+test[[:space:]]*$' "${DOCKERFILE}"; then
    if [[ "${is_legacy}" == "true" ]]; then
        echo "::notice::OpenEMR ${version} predates ${DOCKERFILE}'s test stage, so its image still ships the test files; skipping the check"
        exit 0
    fi
    fail "${DOCKERFILE} for OpenEMR ${version} has no 'FROM <stage> AS test' stage. Only releases before ${FIRST_VERSION_WITH_TEST_STAGE} may ship test files; restore the stage or this check."
fi

if [[ -n "${BUILD_CONTEXT:-}" ]]; then
    docker build --target final --tag "${IMAGE}" "${BUILD_CONTEXT}"
fi
if ! docker image inspect "${IMAGE}" >/dev/null 2>&1; then
    docker pull "${IMAGE}" >/dev/null
fi

if [[ -n "${SOURCE_REF:-}" ]]; then
    fetch_ref="${SOURCE_REF}"
else
    commit=$(docker run --rm --entrypoint cat "${IMAGE}" "${COMMIT_FILE}") \
        || fail "${IMAGE} has no ${COMMIT_FILE}; the release Dockerfile must record the commit its source came from"
    [[ "${commit}" =~ ^[0-9a-f]{40}$ ]] \
        || fail "${IMAGE}'s ${COMMIT_FILE} holds '${commit}', not a commit SHA"
    fetch_ref="${commit}"
fi

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

git init --quiet "${work}/src"
git -C "${work}/src" fetch --quiet --depth 1 "${SOURCE_REPO}" "${fetch_ref}" \
    || fail "cannot fetch ${fetch_ref} from ${SOURCE_REPO}"
git -C "${work}/src" checkout --quiet FETCH_HEAD
commit=$(git -C "${work}/src" rev-parse HEAD)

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

if [[ "${CHECK_ARCHIVED}" == "true" ]]; then
    { cat "${work}/archived"; printf '%s\n' "${REQUIRED_BUILD_PATHS[@]}"; } | probe missing > "${work}/missing"
else
    printf '%s\n' version.php "${REQUIRED_BUILD_PATHS[@]}" | probe missing > "${work}/missing"
fi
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
    if [[ "${CHECK_ARCHIVED}" == "true" ]]; then
        carries="all ${archived_count} archived files"
    else
        carries="version.php and the build outputs (archived-file check off)"
    fi
    echo "✓ ${IMAGE} carries ${carries} of ${commit} and none of its ${stripped_count} export-ignored files or ${stripped_dir_count} export-ignored directories"
fi
exit "${status}"
