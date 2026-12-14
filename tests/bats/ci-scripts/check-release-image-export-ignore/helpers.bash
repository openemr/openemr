# Helpers for BATS tests of .github/scripts/check-release-image-export-ignore.sh.
#
# Installs a `docker` mock on PATH (see docker-mock.sh) and builds two
# fixtures in a temp dir:
#   - a real git repo standing in for openemr/openemr (SOURCE_REPO), with a
#     .gitattributes export-ignore set shaped like the real one
#   - an image root (MOCK_IMAGE_ROOT): the repo's `git archive` tree plus
#     the build outputs a shipped image adds
# Plain [[ ]] asserts, no bats-assert; same pattern as verify-oci-labels/.

__HELPERS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC2034
CHECK_SCRIPT="$(cd "${__HELPERS_DIR}/../../../.." && pwd)/.github/scripts/check-release-image-export-ignore.sh"

setup_test_dir() {
    CWD=$(mktemp -d)
    export MOCK_DOCKER_LOG="${CWD}/docker.log"
    : > "${MOCK_DOCKER_LOG}"
    local mock_dir="${CWD}/.docker-mock"
    mkdir -p "${mock_dir}"
    cp "${__HELPERS_DIR}/docker-mock.sh" "${mock_dir}/docker"
    chmod +x "${mock_dir}/docker"
    export PATH="${mock_dir}:${PATH}"
    unset MOCK_DOCKER_IMAGE_ABSENT MOCK_DOCKER_PULL_FAILS MOCK_SOURCE_COMMIT BUILD_CONTEXT VERSION_FILE BRANCH SOURCE_REF CHECK_ARCHIVED
    cd "${CWD}" || exit 1
    export GIT_CONFIG_NOSYSTEM=1 HOME="${CWD}"
    git config --global user.email bats@example.invalid
    git config --global user.name bats
    git config --global init.defaultBranch master
}

teardown_test_dir() {
    [[ -n "${CWD:-}" ]] && rm -rf "${CWD}"
}

# make_source_repo [extra .gitattributes lines...]
make_source_repo() {
    local repo="${CWD}/source"
    mkdir -p "${repo}"/{src,interface,library,sql,tests/Unit,tools/release,ci,.github/workflows,docker/production,docker/release,docs}
    echo '<?php' > "${repo}/version.php"
    echo '<?php' > "${repo}/src/Foo.php"
    echo '<?php' > "${repo}/interface/main.php"
    echo '<?php' > "${repo}/library/lib.php"
    echo 'SELECT 1;' > "${repo}/sql/database.sql"
    echo '<?php' > "${repo}/tests/bootstrap.php"
    echo '<?php' > "${repo}/tests/Unit/FooTest.php"
    echo '<?php' > "${repo}/tools/release/x.php"
    echo 'ci' > "${repo}/ci/run.sh"
    echo 'on: push' > "${repo}/.github/workflows/a.yml"
    echo 'services:' > "${repo}/docker/production/docker-compose.yml"
    echo 'FROM alpine' > "${repo}/docker/release/Dockerfile"
    echo '<phpunit/>' > "${repo}/phpunit.xml"
    echo 'cafe' > "${repo}/docs/café.txt"
    ln -s ../version.php "${repo}/docs/version-link.php"
    {
        printf '%s\n' \
            '.github/ export-ignore' \
            'ci/ export-ignore' \
            'docker/* export-ignore' \
            'docker/production/ -export-ignore' \
            'docker/production/** -export-ignore' \
            'tests/ export-ignore' \
            'tools/ export-ignore' \
            'phpunit*.xml export-ignore' \
            '.gitattributes export-ignore'
        local line
        for line in "$@"; do printf '%s\n' "${line}"; done
    } > "${repo}/.gitattributes"
    git -C "${repo}" init --quiet
    git -C "${repo}" add -A
    git -C "${repo}" commit --quiet -m fixture
    export SOURCE_REPO="${repo}"
}

# Add a file to the source repo and commit it.
add_source_file() {
    local path="$1"
    mkdir -p "$(dirname "${SOURCE_REPO}/${path}")"
    echo x > "${SOURCE_REPO}/${path}"
    git -C "${SOURCE_REPO}" add -A
    git -C "${SOURCE_REPO}" commit --quiet -m "add ${path}"
}

# Image root = the source's git archive at HEAD plus shipped build outputs,
# and the image records HEAD as its source commit.
make_image_root() {
    MOCK_SOURCE_COMMIT=$(git -C "${SOURCE_REPO}" rev-parse HEAD)
    export MOCK_SOURCE_COMMIT
    export MOCK_IMAGE_ROOT="${CWD}/image-root"
    rm -rf "${MOCK_IMAGE_ROOT}"
    mkdir -p "${MOCK_IMAGE_ROOT}"
    git -C "${SOURCE_REPO}" archive HEAD | tar -x -C "${MOCK_IMAGE_ROOT}"
    mkdir -p "${MOCK_IMAGE_ROOT}/vendor" "${MOCK_IMAGE_ROOT}/public"
    echo x > "${MOCK_IMAGE_ROOT}/vendor/autoload.php"
    echo x > "${MOCK_IMAGE_ROOT}/openemr.sh"
}

# Write the Dockerfile the script reads. $1 = the test-stage line ('' omits it).
write_dockerfile() {
    local stage_line="$1"
    export DOCKERFILE="${CWD}/Dockerfile"
    {
        echo 'FROM alpine AS base'
        echo 'FROM base AS production'
        [[ -n "${stage_line}" ]] && echo "${stage_line}"
        echo 'FROM production AS final'
    } > "${DOCKERFILE}"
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

# Standard passing setup for OpenEMR version $1 (default: master's 8.7.0).
standard_fixture() {
    write_version "${1:-8.7.0}"
    export IMAGE=openemr/openemr:check
    make_source_repo
    make_image_root
    write_dockerfile 'FROM production AS test'
}
