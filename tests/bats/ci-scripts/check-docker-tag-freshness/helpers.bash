# Helpers for BATS tests of .github/scripts/check-docker-tag-freshness.sh.
#
# Installs a `curl` mock on PATH (see curl-mock.sh for the per-tag
# fixture contract) so the script under test never hits Docker Hub.
# Pattern follows tests/bats/ci-scripts/verify-dockerhub-tag-exists/ --
# standalone bash, plain [[ ]] asserts, no bats-support/bats-assert.

__HELPERS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC2034
CHECK_FRESHNESS_SCRIPT="$(cd "${__HELPERS_DIR}/../../../.." && pwd)/.github/scripts/check-docker-tag-freshness.sh"

# 2026-12-12T12:00:00Z -- the fixed "now" every test measures against.
FIXED_NOW_EPOCH=1797076800

setup_test_dir() {
    # `mktemp -d` (no `-t <template>`) -- BusyBox's mktemp in the
    # bats/bats:1.13.0 Alpine image rejects the `-t` form GNU mktemp
    # accepts.
    CWD=$(mktemp -d)
    local mock_bin="${CWD}/.curl-mock"
    mkdir -p "${mock_bin}" "${CWD}/fixtures"
    cp "${__HELPERS_DIR}/curl-mock.sh" "${mock_bin}/curl"
    chmod +x "${mock_bin}/curl"
    export PATH="${mock_bin}:${PATH}"
    export MOCK_CURL_DIR="${CWD}/fixtures"
    : > "${MOCK_CURL_DIR}/calls.log"
    cd "${CWD}" || exit 1

    export NOW_EPOCH="${FIXED_NOW_EPOCH}"
    export TARGETS=$'master next\nrel-860 latest'
}

teardown_test_dir() {
    cd /
    export PATH="${PATH#"${CWD}/.curl-mock":}"
    rm -rf "${CWD}"
    unset MOCK_CURL_DIR NOW_EPOCH TARGETS MAX_AGE_HOURS REPO REPORT_FILE
}

# pushed_hours_ago <tag> <hours> -- Docker Hub 200 body whose
# tag_last_pushed is <hours> before FIXED_NOW_EPOCH.
pushed_hours_ago() {
    pushed_seconds_ago "$1" "$(($2 * 3600))"
}

# pushed_seconds_ago <tag> <seconds> -- same, at second granularity.
pushed_seconds_ago() {
    local tag="$1" seconds="$2" ts
    ts=$(jq -rn --argjson e "$((FIXED_NOW_EPOCH - seconds))" '$e | todate')
    # Docker Hub returns fractional seconds; keep that shape.
    ts="${ts%Z}.253744Z"
    printf '{"name":"%s","last_updated":"%s","tag_last_pushed":"%s"}' "${tag}" "${ts}" "${ts}" \
        > "${MOCK_CURL_DIR}/${tag}.body"
}

http_status() {
    printf '%s' "$2" > "${MOCK_CURL_DIR}/$1.code"
}

curl_fails() {
    printf '%s' "$2" > "${MOCK_CURL_DIR}/$1.exit"
}
