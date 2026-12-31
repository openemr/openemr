#!/usr/bin/env bash
#
# Check that the release Docker image ships the same files, with the same
# contents, as the release tarball built from the same commit.
#
# docker/release/Dockerfile builds its tree the way the tarball build
# (tools/release/src/PackageAssembler.php) does: git archive, composer
# install --no-dev, npm ci and npm run build, then build.xml's vendor-clean
# and assets-clean. The two builds are separate code, so this compares
# their output: the caller builds the tarball from the commit the image
# records in /root/openemr-source-commit and passes it here.
#
# Paths and checksums must match, except:
#   IMAGE_ONLY     the container's startup scripts, which only the image has
#   TARBALL_ONLY   the webpack cache the tarball build leaves behind
#   CONTENT_DIFFS  composer files that differ by design: the image's
#                  autoloader uses APCu (dump-autoload --apcu), and
#                  installed.php records the root package's version only
#                  where composer could read it from git
# File modes are not compared: the image sets its own (400/500, apache).
#
# Releases before FIRST_VERSION were built before the Dockerfile ran the
# tarball's steps, so they skip. The version comes from the checked-out
# version.php, as in check-release-image-export-ignore.sh.
#
# Called from .github/workflows/docker-test-core.yml (release image), first
# with GATE_ONLY=true to decide whether to build the tarball at all.
#
# Inputs (env)
#   GATE_ONLY     true: print run=true or run=false (for GITHUB_OUTPUT) and
#                 exit. Needs only VERSION_FILE.
#   IMAGE         required unless GATE_ONLY. The image to check.
#   TARBALL       required unless GATE_ONLY. openemr-<version>.tar.gz.
#   VERSION_FILE  default version.php.
#
# Exit codes
#   0   the image matches the tarball, a release before FIRST_VERSION
#       skipped, or GATE_ONLY printed its answer
#   1   a difference outside the allowed ones, an input is missing, or the
#       version, the tarball or the image can't be read

set -euo pipefail
shopt -s inherit_errexit

FIRST_VERSION=8.7.0
WEB_ROOT=/var/www/localhost/htdocs/openemr
IMAGE_ONLY=(auto_configure.php openemr.sh ssl.sh xdebug.sh)
TARBALL_ONLY_PREFIXES=(.webpack-cache/)
CONTENT_DIFFS=(vendor/composer/autoload_real.php vendor/composer/installed.php)
# A real tree has tens of thousands of files; fewer means a listing failed.
MIN_FILES=1000
MAX_LISTED=50

fail() {
    echo "::error::$*"
    exit 1
}

VERSION_FILE="${VERSION_FILE:-version.php}"
[[ -f "${VERSION_FILE}" ]] || fail "version file not found: ${VERSION_FILE}"
version_part() {
    sed -n "s/^[[:space:]]*\\\$v_$1[[:space:]]*=[[:space:]]*'\\([0-9][0-9]*\\)';.*/\\1/p" "${VERSION_FILE}" | head -n 1
}
major=$(version_part major)
minor=$(version_part minor)
patch=$(version_part patch)
version="${major}.${minor}.${patch}"
[[ "${version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "cannot read the version from ${VERSION_FILE} (got '${version}')"
oldest=$(printf '%s\n' "${version}" "${FIRST_VERSION}" | sort -V | head -n 1)
is_legacy=false
if [[ "${version}" != "${FIRST_VERSION}" && "${oldest}" == "${version}" ]]; then
    is_legacy=true
fi

if [[ "${GATE_ONLY:-false}" == "true" ]]; then
    if [[ "${is_legacy}" == "true" ]]; then
        echo "run=false"
    else
        echo "run=true"
    fi
    exit 0
fi
if [[ "${is_legacy}" == "true" ]]; then
    echo "::notice::OpenEMR ${version} predates the image build matching the tarball's (${FIRST_VERSION}); skipping the parity check"
    exit 0
fi

[[ -n "${IMAGE:-}" ]] || fail "IMAGE is required"
[[ -n "${TARBALL:-}" ]] || fail "TARBALL is required"
[[ -f "${TARBALL}" ]] || fail "tarball not found: ${TARBALL}"

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

# One line per entry: "<sha256>  <path>" for a file, "symlink:<target>  <path>"
# for a link, so a link retargeted on one side differs like a changed file.
# POSIX sh and busybox tools, so the same script lists the image.
# shellcheck disable=SC2016
LIST_SCRIPT='cd "$1" || exit 1
find . -type f -exec sha256sum {} + | sed "s|  \./|  |"
find . -type l -exec sh -c '\''for l; do printf "symlink:%s  %s\n" "$(readlink "$l")" "${l#./}"; done'\'' sh {} +'

echo "Listing ${IMAGE}:${WEB_ROOT}"
docker run --rm -i --entrypoint sh "${IMAGE}" -c "${LIST_SCRIPT}" sh "${WEB_ROOT}" \
    > "${work}/image.raw" || fail "cannot list ${WEB_ROOT} in ${IMAGE}"

echo "Listing ${TARBALL}"
mkdir "${work}/tarball"
tar -xzf "${TARBALL}" -C "${work}/tarball" || fail "cannot extract ${TARBALL}"
find "${work}/tarball" -mindepth 1 -maxdepth 1 > "${work}/tops"
mapfile -t tops < "${work}/tops"
[[ ${#tops[@]} -eq 1 && -d "${tops[0]}" ]] || fail "${TARBALL} must unpack to a single directory"
sh -c "${LIST_SCRIPT}" sh "${tops[0]}" > "${work}/tarball.raw" || fail "cannot list ${TARBALL}"

# path<TAB>checksum, sorted by path
to_tsv() {
    awk '{ i = index($0, "  "); print substr($0, i + 2) "\t" substr($0, 1, i - 1) }' "$1" | LC_ALL=C sort
}
to_tsv "${work}/image.raw" > "${work}/image.tsv"
to_tsv "${work}/tarball.raw" > "${work}/tarball.tsv"
image_count=$(wc -l < "${work}/image.tsv")
tarball_count=$(wc -l < "${work}/tarball.tsv")
(( image_count >= MIN_FILES )) || fail "only ${image_count} files listed in ${IMAGE}; the listing failed"
(( tarball_count >= MIN_FILES )) || fail "only ${tarball_count} files listed in ${TARBALL}; the listing failed"

cut -f1 "${work}/image.tsv" > "${work}/image.paths"
cut -f1 "${work}/tarball.tsv" > "${work}/tarball.paths"

allowed_image_only=$(printf '%s\n' "${IMAGE_ONLY[@]}")
LC_ALL=C comm -23 "${work}/image.paths" "${work}/tarball.paths" \
    | { grep -vxF -e "${allowed_image_only}" || true; } > "${work}/image-only"

LC_ALL=C comm -13 "${work}/image.paths" "${work}/tarball.paths" > "${work}/tarball-only.all"
cp "${work}/tarball-only.all" "${work}/tarball-only"
for prefix in "${TARBALL_ONLY_PREFIXES[@]}"; do
    awk -v p="${prefix}" 'substr($0, 1, length(p)) != p' "${work}/tarball-only" > "${work}/tarball-only.next"
    mv "${work}/tarball-only.next" "${work}/tarball-only"
done

allowed_content=$(printf '%s\n' "${CONTENT_DIFFS[@]}")
awk -F'\t' 'NR == FNR { sum[$1] = $2; next } ($1 in sum) && sum[$1] != $2 { print $1 }' \
    "${work}/tarball.tsv" "${work}/image.tsv" \
    | { grep -vxF -e "${allowed_content}" || true; } > "${work}/content"

status=0
# Print one kind of difference, if there is any, and record the failure.
report() {
    local file="$1" what="$2" count
    count=$(wc -l < "${file}")
    (( count > 0 )) || return 0
    status=1
    echo "::error::${count} ${what}:"
    head -n "${MAX_LISTED}" "${file}" | sed 's/^/  /'
    (( count <= MAX_LISTED )) || echo "  ... and $((count - MAX_LISTED)) more"
}

report "${work}/image-only" "files only in the image (the tarball does not ship them)"
report "${work}/tarball-only" "files only in the tarball (the image does not ship them)"
report "${work}/content" "files whose contents differ between the image and the tarball"
if (( status != 0 )); then
    echo "::error::${IMAGE} does not match ${TARBALL}. docker/release/Dockerfile must build its tree the way tools/release/src/PackageAssembler.php does."
    exit 1
fi
echo "✓ ${IMAGE} matches ${TARBALL}: ${image_count} entries in the image, ${tarball_count} in the tarball, differing only where allowed"
