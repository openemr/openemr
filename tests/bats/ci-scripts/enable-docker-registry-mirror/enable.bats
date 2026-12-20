# BATS tests for .github/scripts/enable-docker-registry-mirror.sh
#
# Runs against mock sudo/systemctl/docker (see helpers.bash). Covers:
#   - refusing to run outside GitHub Actions
#   - no daemon.json, an empty one, and one with other settings
#   - keeping mirrors that are already configured, and not restarting
#     (but still checking dockerd answers) when the mirror is already there
#   - MIRROR_URL override
#   - invalid, multi-document, and non-object daemon.json left untouched;
#     whitespace-only treated as {}
#   - waiting for dockerd after the restart, and giving up

load 'helpers'

setup() {
    setup_test_dir
}

teardown() {
    teardown_test_dir
}

@test "outside GitHub Actions -> exit 1 and nothing changes" {
    GITHUB_ACTIONS='' run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::"*"only runs in GitHub Actions"* ]]
    [[ ! -e "${DAEMON_JSON}" ]]
    [[ ! -e "${CWD}/systemctl.log" ]]
}

@test "no daemon.json -> creates one with the mirror and restarts dockerd" {
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(jq -c '."registry-mirrors"' "${DAEMON_JSON}")" == '["https://mirror.gcr.io"]' ]]
    [[ "$(< "${CWD}/systemctl.log")" == 'restart docker' ]]
    [[ "$(< "${CWD}/docker.log")" == 'info' ]]
}

@test "empty daemon.json -> treated as {}" {
    : > "${DAEMON_JSON}"
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(jq -c . "${DAEMON_JSON}")" == '{"registry-mirrors":["https://mirror.gcr.io"]}' ]]
}

@test "existing settings are kept" {
    printf '%s\n' '{"exec-opts":["native.cgroupdriver=cgroupfs"],"cgroup-parent":"/actions_job"}' > "${DAEMON_JSON}"
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(jq -c '."exec-opts"' "${DAEMON_JSON}")" == '["native.cgroupdriver=cgroupfs"]' ]]
    [[ "$(jq -r '."cgroup-parent"' "${DAEMON_JSON}")" == '/actions_job' ]]
    [[ "$(jq -c '."registry-mirrors"' "${DAEMON_JSON}")" == '["https://mirror.gcr.io"]' ]]
}

@test "other mirrors are kept, with the new mirror first" {
    printf '%s\n' '{"registry-mirrors":["https://other.example"]}' > "${DAEMON_JSON}"
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(jq -c '."registry-mirrors"' "${DAEMON_JSON}")" == '["https://mirror.gcr.io","https://other.example"]' ]]
}

@test "mirror already configured -> exit 0 without rewriting or restarting" {
    printf '%s\n' '{"registry-mirrors":["https://mirror.gcr.io"]}' > "${DAEMON_JSON}"
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"already a registry mirror"* ]]
    [[ ! -e "${CWD}/systemctl.log" ]]
    [[ "$(< "${CWD}/docker.log")" == 'info' ]]
}

@test "mirror already configured but dockerd down -> exit 1 without restarting" {
    printf '%s\n' '{"registry-mirrors":["https://mirror.gcr.io"]}' > "${DAEMON_JSON}"
    MOCK_DOCKER_INFO_FAILURES='100' DOCKER_READY_TIMEOUT='1' \
        run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::dockerd did not answer"* ]]
    [[ ! -e "${CWD}/systemctl.log" ]]
}

@test "MIRROR_URL overrides the default mirror" {
    MIRROR_URL='https://mirror.example' run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(jq -c '."registry-mirrors"' "${DAEMON_JSON}")" == '["https://mirror.example"]' ]]
}

@test "invalid daemon.json -> exit 1, file untouched, no restart" {
    printf '%s\n' '{not json' > "${DAEMON_JSON}"
    cp "${DAEMON_JSON}" "${CWD}/daemon.json.orig"
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::"*"is not a single JSON object"* ]]
    cmp "${CWD}/daemon.json.orig" "${DAEMON_JSON}"
    [[ ! -e "${CWD}/systemctl.log" ]]
}

@test "several JSON documents -> exit 1, file untouched, no restart" {
    printf '%s\n' '{}{}' > "${DAEMON_JSON}"
    cp "${DAEMON_JSON}" "${CWD}/daemon.json.orig"
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"is not a single JSON object"* ]]
    cmp "${CWD}/daemon.json.orig" "${DAEMON_JSON}"
    [[ ! -e "${CWD}/systemctl.log" ]]
}

@test "JSON that is not an object -> exit 1, file untouched, no restart" {
    printf '%s\n' '[]' > "${DAEMON_JSON}"
    cp "${DAEMON_JSON}" "${CWD}/daemon.json.orig"
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 1 ]]
    cmp "${CWD}/daemon.json.orig" "${DAEMON_JSON}"
    [[ ! -e "${CWD}/systemctl.log" ]]
}

@test "whitespace-only daemon.json -> treated as {}" {
    printf '  \n\n' > "${DAEMON_JSON}"
    run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(jq -c . "${DAEMON_JSON}")" == '{"registry-mirrors":["https://mirror.gcr.io"]}' ]]
    [[ "$(< "${CWD}/systemctl.log")" == 'restart docker' ]]
}

@test "dockerd slow to answer -> waits, then exit 0" {
    MOCK_DOCKER_INFO_FAILURES='2' run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "$(wc -l < "${CWD}/docker.log")" -eq 3 ]]
}

@test "dockerd never answers -> exit 1 after DOCKER_READY_TIMEOUT" {
    MOCK_DOCKER_INFO_FAILURES='100' DOCKER_READY_TIMEOUT='2' \
        run bash "${ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::dockerd did not answer within 2s"* ]]
}
