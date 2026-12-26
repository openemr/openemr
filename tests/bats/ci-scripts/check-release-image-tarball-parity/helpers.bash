# Helpers for BATS tests of .github/scripts/check-release-image-tarball-parity.sh.
#
# Installs a `docker` mock on PATH (see docker-mock.sh) and builds two
# fixture trees in a temp dir that start out identical:
#   - TREE_ROOT/openemr-9.9.9, packed into TARBALL by pack_tarball
#   - MOCK_IMAGE_ROOT, which the mock serves as the image's web root
# Plain [[ ]] asserts, no bats-assert; same pattern as verify-oci-labels/.

__HELPERS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC2034
CHECK_SCRIPT="$(cd "${__HELPERS_DIR}/../../../.." && pwd)/.github/scripts/check-release-image-tarball-parity.sh"

# The script treats fewer files than this as a failed listing.
FIXTURE_FILES=1000

setup_test_dir() {
    CWD=$(mktemp -d)
    export MOCK_DOCKER_LOG="${CWD}/docker.log"
    : > "${MOCK_DOCKER_LOG}"
    local mock_dir="${CWD}/.docker-mock"
    mkdir -p "${mock_dir}"
    cp "${__HELPERS_DIR}/docker-mock.sh" "${mock_dir}/docker"
    chmod +x "${mock_dir}/docker"
    export PATH="${mock_dir}:${PATH}"
    unset MOCK_DOCKER_RUN_FAILS GATE_ONLY IMAGE TARBALL VERSION_FILE
    cd "${CWD}" || exit 1
}

teardown_test_dir() {
    [[ -n "${CWD:-}" ]] && rm -rf "${CWD}"
}

# Write the version.php the script reads, in the real file's format.
# $1 = x.y.z
write_version() {
    local major minor patch
    IFS=. read -r major minor patch <<< "$1"
    export VERSION_FILE="${CWD}/version.php"
    {
        echo '<?php'
        echo "\$v_major = '${major}';"
        echo "\$v_minor = '${minor}';"
        echo "\$v_patch = '${patch}';"
        echo "\$v_tag = '-dev';"
        echo '$v_database = 999;'
    } > "${VERSION_FILE}"
}

# Fill a tree with FIXTURE_FILES files plus a few shaped like the real one.
fill_tree() {
    local root="$1" i
    mkdir -p "${root}/src/gen" "${root}/vendor/composer" "${root}/public/assets" "${root}/Documentation/Process Guides"
    for ((i = 0; i < FIXTURE_FILES; i++)); do
        echo "${i}" > "${root}/src/gen/f${i}.php"
    done
    echo '<?php' > "${root}/version.php"
    echo 'autoload' > "${root}/vendor/composer/autoload_real.php"
    echo 'installed' > "${root}/vendor/composer/installed.php"
    echo 'css' > "${root}/public/assets/app.css"
    echo 'guide' > "${root}/Documentation/Process Guides/a guide.txt"
    ln -s ../version.php "${root}/public/version-link.php"
}

# Standard passing setup: identical trees, version $1 (default 8.7.0).
standard_fixture() {
    write_version "${1:-8.7.0}"
    export IMAGE=openemr/openemr:check
    export TREE_ROOT="${CWD}/tarball-tree"
    export MOCK_IMAGE_ROOT="${CWD}/image-root"
    fill_tree "${TREE_ROOT}/openemr-9.9.9"
    fill_tree "${MOCK_IMAGE_ROOT}"
    export TARBALL="${CWD}/openemr-9.9.9.tar.gz"
    pack_tarball
}

# (Re)pack TREE_ROOT into TARBALL after a test changes the tarball tree.
pack_tarball() {
    tar -czf "${TARBALL}" -C "${TREE_ROOT}" .
}

# Write a file into one side. $1 = image|tarball, $2 = path, $3 = content.
put() {
    local root
    if [[ "$1" == image ]]; then root="${MOCK_IMAGE_ROOT}"; else root="${TREE_ROOT}/openemr-9.9.9"; fi
    mkdir -p "$(dirname "${root}/$2")"
    echo "${3:-x}" > "${root}/$2"
    [[ "$1" == image ]] || pack_tarball
}
