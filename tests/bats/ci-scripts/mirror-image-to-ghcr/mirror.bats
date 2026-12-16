# BATS tests for .github/scripts/mirror-image-to-ghcr.sh
#
# Runs the script against a mock `docker` (see helpers.bash +
# docker-mock.sh) and asserts on the imagetools calls it makes.

load 'helpers'

setup() {
    setup_test_dir
}

teardown() {
    teardown_test_dir
}

@test "copies each ref from Docker Hub to GHCR" {
    IMAGE_REFS="openemr/openemr:8.2.0 openemr/openemr:latest" run bash "${MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(< "${MOCK_DOCKER_LOG}")" == "buildx imagetools create -t ghcr.io/openemr/openemr:8.2.0 docker.io/openemr/openemr:8.2.0"$'\n'"buildx imagetools create -t ghcr.io/openemr/openemr:latest docker.io/openemr/openemr:latest" ]]
}

@test "accepts comma-separated refs" {
    IMAGE_REFS="openemr/openemr:flex-3.22-php-8.4,openemr/openemr:flex" run bash "${MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(wc -l < "${MOCK_DOCKER_LOG}" | tr -d ' ')" == "2" ]]
    grep -qF 'ghcr.io/openemr/openemr:flex-3.22-php-8.4 docker.io/openemr/openemr:flex-3.22-php-8.4' "${MOCK_DOCKER_LOG}"
    grep -qF 'ghcr.io/openemr/openemr:flex docker.io/openemr/openemr:flex' "${MOCK_DOCKER_LOG}"
}

@test "accepts newline-separated refs" {
    IMAGE_REFS=$'openemr/openemr:next\nopenemr/openemr:dev\n' run bash "${MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(wc -l < "${MOCK_DOCKER_LOG}" | tr -d ' ')" == "2" ]]
}

@test "skips dated tags" {
    IMAGE_REFS="openemr/openemr:8.2.0 openemr/openemr:8.2.0-2026-07-29" run bash "${MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(< "${MOCK_DOCKER_LOG}")" == "buildx imagetools create -t ghcr.io/openemr/openemr:8.2.0 docker.io/openemr/openemr:8.2.0" ]]
    [[ "${output}" == *"skip openemr/openemr:8.2.0-2026-07-29 (dated tag)"* ]]
}

@test "honors SOURCE_REGISTRY and MIRROR_REGISTRY" {
    IMAGE_REFS="openemr/dev-php-fpm:8.4" SOURCE_REGISTRY="registry.example" MIRROR_REGISTRY="quay.io" run bash "${MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(< "${MOCK_DOCKER_LOG}")" == "buildx imagetools create -t quay.io/openemr/dev-php-fpm:8.4 registry.example/openemr/dev-php-fpm:8.4" ]]
}

@test "keeps going after a failed copy and exits 1" {
    export MOCK_DOCKER_FAIL_MATCH="openemr/openemr:8.2.0"
    IMAGE_REFS="openemr/openemr:8.2.0 openemr/openemr:latest" run bash "${MIRROR_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "$(wc -l < "${MOCK_DOCKER_LOG}" | tr -d ' ')" == "2" ]]
    [[ "${output}" == *"error: failed to mirror openemr/openemr:8.2.0 to ghcr.io"* ]]
}

@test "emits a GitHub annotation under Actions" {
    export MOCK_DOCKER_FAIL_MATCH="latest"
    GITHUB_ACTIONS=true IMAGE_REFS="openemr/openemr:latest" run bash "${MIRROR_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::failed to mirror openemr/openemr:latest to ghcr.io"* ]]
}

@test "only dated tags is a no-op success" {
    IMAGE_REFS="openemr/openemr:8.2.0-2026-07-29" run bash "${MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ! -s "${MOCK_DOCKER_LOG}" ]]
}

@test "fails when IMAGE_REFS is unset" {
    run bash "${MIRROR_SCRIPT}"
    [[ ${status} -ne 0 ]]
    [[ "${output}" == *"IMAGE_REFS env var is required"* ]]
}
