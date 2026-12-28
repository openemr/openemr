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

# Print the logged `imagetools create` calls, one per line.
creates() {
    grep '^buildx imagetools create ' "${MOCK_DOCKER_LOG}" || true
}

# Print how many logged calls start with $1.
count_calls() {
    grep -c "^$1" "${MOCK_DOCKER_LOG}" || true
}

@test "copies each ref from Docker Hub to GHCR by digest" {
    IMAGE_REFS="openemr/openemr:8.2.0 openemr/openemr:latest" run bash "${mirror_script}"
    (( status == 0 ))
    [[ "$(creates)" == "buildx imagetools create -t ghcr.io/openemr/openemr:8.2.0 docker.io/openemr/openemr@sha256:feed"$'\n'"buildx imagetools create -t ghcr.io/openemr/openemr:latest docker.io/openemr/openemr@sha256:feed" ]]
}

@test "resolves each tag once and copies that digest to every mirror" {
    export MOCK_DIGEST="sha256:abc123"
    IMAGE_REFS="openemr/dev-php-fpm:8.4" MIRRORS="ghcr.io public.ecr.aws/r8y7r5t8 quay.io" run bash "${mirror_script}"
    (( status == 0 ))
    (( $(count_calls 'buildx imagetools inspect ') == 1 ))
    grep -qxF 'buildx imagetools inspect --format {{json .Manifest}} docker.io/openemr/dev-php-fpm:8.4' "${MOCK_DOCKER_LOG}"
    [[ "$(creates)" == "buildx imagetools create -t ghcr.io/openemr/dev-php-fpm:8.4 docker.io/openemr/dev-php-fpm@sha256:abc123"$'\n'"buildx imagetools create -t public.ecr.aws/r8y7r5t8/dev-php-fpm:8.4 docker.io/openemr/dev-php-fpm@sha256:abc123"$'\n'"buildx imagetools create -t quay.io/openemr/dev-php-fpm:8.4 docker.io/openemr/dev-php-fpm@sha256:abc123" ]]
}

@test "accepts comma-separated refs" {
    IMAGE_REFS="openemr/openemr:flex-3.22-php-8.4,openemr/openemr:flex" run bash "${mirror_script}"
    (( status == 0 ))
    (( $(count_calls 'buildx imagetools create ') == 2 ))
    creates | grep -qF -- '-t ghcr.io/openemr/openemr:flex-3.22-php-8.4 '
    creates | grep -qF -- '-t ghcr.io/openemr/openemr:flex '
}

@test "accepts newline-separated refs" {
    IMAGE_REFS=$'openemr/openemr:next\nopenemr/openemr:dev\n' run bash "${mirror_script}"
    (( status == 0 ))
    (( $(count_calls 'buildx imagetools create ') == 2 ))
}

@test "skips dated tags" {
    IMAGE_REFS="openemr/openemr:8.2.0 openemr/openemr:8.2.0-2026-07-29" run bash "${mirror_script}"
    (( status == 0 ))
    [[ "$(creates)" == "buildx imagetools create -t ghcr.io/openemr/openemr:8.2.0 docker.io/openemr/openemr@sha256:feed" ]]
    (( $(count_calls 'buildx imagetools inspect ') == 1 ))
    [[ "${output}" == *"skip openemr/openemr:8.2.0-2026-07-29 (dated tag)"* ]]
}

@test "honors SOURCE_REGISTRY" {
    IMAGE_REFS="openemr/dev-php-fpm:8.4" SOURCE_REGISTRY="registry.example" run bash "${mirror_script}"
    (( status == 0 ))
    grep -qxF 'buildx imagetools inspect --format {{json .Manifest}} registry.example/openemr/dev-php-fpm:8.4' "${MOCK_DOCKER_LOG}"
    [[ "$(creates)" == "buildx imagetools create -t ghcr.io/openemr/dev-php-fpm:8.4 registry.example/openemr/dev-php-fpm@sha256:feed" ]]
}

@test "keeps copying to other mirrors after one fails and exits 1" {
    export MOCK_DOCKER_FAIL_MATCH="-t ghcr.io/"
    IMAGE_REFS="openemr/openemr:8.2.0" MIRRORS="ghcr.io quay.io" run bash "${mirror_script}"
    (( status == 1 ))
    (( $(count_calls 'buildx imagetools create ') == 2 ))
    creates | grep -qF -- '-t quay.io/openemr/openemr:8.2.0 '
    [[ "${output}" == *"error: failed to mirror openemr/openemr:8.2.0 to ghcr.io/openemr/openemr:8.2.0"* ]]
}

@test "skips a ref whose digest lookup fails, copies the rest, and exits 1" {
    export MOCK_DOCKER_FAIL_MATCH="inspect --format {{json .Manifest}} docker.io/openemr/openemr:8.2.0"
    IMAGE_REFS="openemr/openemr:8.2.0 openemr/openemr:latest" run bash "${mirror_script}"
    (( status == 1 ))
    [[ "$(creates)" == "buildx imagetools create -t ghcr.io/openemr/openemr:latest docker.io/openemr/openemr@sha256:feed" ]]
    [[ "${output}" == *"error: failed to resolve docker.io/openemr/openemr:8.2.0"* ]]
}

@test "emits a GitHub annotation under Actions" {
    export MOCK_DOCKER_FAIL_MATCH="-t ghcr.io/"
    GITHUB_ACTIONS=true IMAGE_REFS="openemr/openemr:latest" run bash "${mirror_script}"
    (( status == 1 ))
    [[ "${output}" == *"::error::failed to mirror openemr/openemr:latest to ghcr.io/openemr/openemr:latest"* ]]
}

@test "only dated tags is a no-op success" {
    IMAGE_REFS="openemr/openemr:8.2.0-2026-07-29" run bash "${mirror_script}"
    (( status == 0 ))
    [[ ! -s "${MOCK_DOCKER_LOG}" ]]
}

@test "fails when IMAGE_REFS is unset" {
    run bash "${mirror_script}"
    (( status != 0 ))
    [[ "${output}" == *"IMAGE_REFS env var is required"* ]]
}
