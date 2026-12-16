# Helpers for BATS tests of .github/scripts/mirror-image-to-ghcr.sh.
#
# Loaded by mirror.bats via `load 'helpers'`. Installs a `docker` mock
# on PATH (see docker-mock.sh) so the script under test never touches a
# registry.

__HELPERS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC2034
MIRROR_SCRIPT="$(cd "${__HELPERS_DIR}/../../../.." && pwd)/.github/scripts/mirror-image-to-ghcr.sh"

setup_test_dir() {
    CWD=$(mktemp -d)

    export MOCK_DOCKER_LOG="${CWD}/docker.log"
    : > "${MOCK_DOCKER_LOG}"

    local mock_dir="${CWD}/.docker-mock"
    mkdir -p "${mock_dir}"
    cp "${__HELPERS_DIR}/docker-mock.sh" "${mock_dir}/docker"
    chmod +x "${mock_dir}/docker"
    export PATH="${mock_dir}:${PATH}"

    cd "${CWD}" || exit 1
    unset GITHUB_ACTIONS IMAGE_REFS SOURCE_REGISTRY MIRROR_REGISTRY MOCK_DOCKER_FAIL_MATCH
}

teardown_test_dir() {
    cd /
    export PATH="${PATH#"${CWD}/.docker-mock":}"
    rm -rf "${CWD}"
    unset MOCK_DOCKER_LOG MOCK_DOCKER_FAIL_MATCH IMAGE_REFS SOURCE_REGISTRY MIRROR_REGISTRY
}
