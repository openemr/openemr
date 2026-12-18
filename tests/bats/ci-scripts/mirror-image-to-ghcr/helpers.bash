# Helpers for BATS tests of .github/scripts/mirror-image-to-ghcr.sh.
#
# Loaded by mirror.bats via `load 'helpers'`. Installs a `docker` mock
# on PATH (see docker-mock.sh) so the script under test never touches a
# registry.

__helpers_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC2034
mirror_script="$(cd "${__helpers_dir}/../../../.." && pwd)/.github/scripts/mirror-image-to-ghcr.sh"

setup_test_dir() {
    test_dir=$(mktemp -d)

    export MOCK_DOCKER_LOG="${test_dir}/docker.log"
    : > "${MOCK_DOCKER_LOG}"

    local mock_dir="${test_dir}/.docker-mock"
    mkdir -p "${mock_dir}"
    cp "${__helpers_dir}/docker-mock.sh" "${mock_dir}/docker"
    chmod +x "${mock_dir}/docker"
    export PATH="${mock_dir}:${PATH}"

    cd "${test_dir}" || exit 1
    unset GITHUB_ACTIONS IMAGE_REFS SOURCE_REGISTRY MIRROR_REGISTRY MIRROR_NAMESPACE MOCK_DOCKER_FAIL_MATCH
}

teardown_test_dir() {
    cd /
    export PATH="${PATH#"${test_dir}/.docker-mock":}"
    rm -rf "${test_dir}"
    unset MOCK_DOCKER_LOG MOCK_DOCKER_FAIL_MATCH IMAGE_REFS SOURCE_REGISTRY MIRROR_REGISTRY MIRROR_NAMESPACE
}
