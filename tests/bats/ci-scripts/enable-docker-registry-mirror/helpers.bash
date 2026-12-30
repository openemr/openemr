# Helpers for BATS tests of .github/scripts/enable-docker-registry-mirror.sh.
#
# Installs `sudo`, `systemctl`, and `docker` mocks on PATH so the script
# under test never touches a real daemon:
#
#   sudo        runs its arguments as the current user.
#   systemctl   appends its arguments to ${CWD}/systemctl.log.
#   docker      `docker info` fails MOCK_DOCKER_INFO_FAILURES times, then
#               succeeds; each call is appended to ${CWD}/docker.log.
#
# Pattern follows tests/bats/ci-scripts/verify-dockerhub-tag-exists/ --
# standalone bash, plain [[ ]] asserts, no bats-support/bats-assert.

__HELPERS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC2034
ENABLE_DOCKER_REGISTRY_MIRROR_SCRIPT="$(cd "${__HELPERS_DIR}/../../../.." && pwd)/.github/scripts/enable-docker-registry-mirror.sh"

setup_test_dir() {
    # `mktemp -d` (no `-t <template>`) -- BusyBox's mktemp in the
    # bats/bats:1.13.0 Alpine image rejects the `-t` form GNU mktemp
    # accepts.
    CWD=$(mktemp -d)

    local mock_dir="${CWD}/.mocks"
    mkdir -p "${mock_dir}"

    cat > "${mock_dir}/sudo" <<'EOF'
#!/usr/bin/env bash
exec "$@"
EOF

    cat > "${mock_dir}/systemctl" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "${MOCK_LOG_DIR}/systemctl.log"
EOF

    cat > "${mock_dir}/docker" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "${MOCK_LOG_DIR}/docker.log"
calls=$(wc -l < "${MOCK_LOG_DIR}/docker.log")
if (( calls <= ${MOCK_DOCKER_INFO_FAILURES:-0} )); then
    exit 1
fi
EOF

    chmod +x "${mock_dir}/sudo" "${mock_dir}/systemctl" "${mock_dir}/docker"
    export PATH="${mock_dir}:${PATH}"
    export MOCK_LOG_DIR="${CWD}"

    cd "${CWD}" || exit 1

    export GITHUB_ACTIONS='true'
    export DAEMON_JSON="${CWD}/daemon.json"
    export MOCK_DOCKER_INFO_FAILURES='0'
}

teardown_test_dir() {
    cd /
    export PATH="${PATH#"${CWD}/.mocks":}"
    rm -rf "${CWD}"
    unset GITHUB_ACTIONS DAEMON_JSON MIRROR_URL DOCKER_READY_TIMEOUT
    unset MOCK_DOCKER_INFO_FAILURES MOCK_LOG_DIR
}
