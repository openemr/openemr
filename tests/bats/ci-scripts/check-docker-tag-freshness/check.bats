# BATS tests for .github/scripts/check-docker-tag-freshness.sh
#
# Runs against a mock `curl` with per-tag fixtures (see helpers.bash +
# curl-mock.sh). Covers:
#   - every tag fresh (exit 0, all-ok report)
#   - one tag stale past MAX_AGE_HOURS (exit 1, named in error + report)
#   - age exactly at the limit is still fresh; one hour over is stale
#   - one missed nightly (~29h) stays under the default 50h limit
#   - MAX_AGE_HOURS override
#   - 404 / unexpected HTTP / curl failure / unreadable timestamp all
#     fail loud, never read as fresh
#   - last_updated fallback when tag_last_pushed is absent
#   - every tag is checked even after an earlier one fails
#   - input guards: TARGETS unset, empty, malformed; bad,
#     leading-zero or overflow-sized MAX_AGE_HOURS
#   - age compared in seconds (50h30m is stale under 50h)
#   - REPO override reaches the URL

load 'helpers'

# jq computes timestamps in the fixtures and parses them in the script.
# GHA ubuntu-24.04 runners ship it; the bats/bats:1.13.0 Alpine image
# does not -- same setup_file pattern dockerhub-delete-tag uses.
setup_file() {
    if ! command -v jq >/dev/null 2>&1; then
        if command -v apk >/dev/null 2>&1; then
            apk add --no-cache jq >/dev/null 2>&1 || true
        elif command -v apt-get >/dev/null 2>&1; then
            apt-get update >/dev/null 2>&1 && apt-get install -y jq >/dev/null 2>&1 || true
        fi
    fi
    if ! command -v jq >/dev/null 2>&1; then
        echo "# skip-reason: 'jq' binary not installable in this environment" >&3
        skip "jq binary required"
    fi
}

setup() {
    setup_test_dir
}

teardown() {
    teardown_test_dir
}

@test "all tags fresh -> exit 0 and all-ok report" {
    pushed_hours_ago next 6
    pushed_hours_ago latest 5
    export REPORT_FILE="${CWD}/report.md"
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"openemr/openemr:next (master): last pushed"*"6h ago"* ]]
    [[ "${output}" == *"All 2 tags were pushed within 50h."* ]]
    [[ "${output}" != *"::error::"* ]]
    grep -q 'All 2 `openemr/openemr` tags were pushed within 50h.' "${REPORT_FILE}"
    grep -q '| `rel-860` | `latest` | .* | ok (5h) |' "${REPORT_FILE}"
}

@test "one tag stale -> exit 1, tag named in error and report" {
    pushed_hours_ago next 77
    pushed_hours_ago latest 5
    export REPORT_FILE="${CWD}/report.md"
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:next (master): last pushed"*"77h ago (limit 50h)"* ]]
    [[ "${output}" == *"::error::1 of 2 tags are stale or could not be checked"* ]]
    grep -q '^1 of 2 `openemr/openemr` tags are stale' "${REPORT_FILE}"
    grep -q '^- `next` (master): last pushed .*, 77h ago$' "${REPORT_FILE}"
    grep -q '| `master` | `next` | .* | \*\*stale: 77h\*\* |' "${REPORT_FILE}"
    grep -q '| `rel-860` | `latest` | .* | ok (5h) |' "${REPORT_FILE}"
}

@test "age exactly at the limit is fresh; one hour over is stale" {
    pushed_hours_ago next 50
    pushed_hours_ago latest 51
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" != *"::error::openemr/openemr:next"* ]]
    [[ "${output}" == *"::error::openemr/openemr:latest (rel-860): last pushed"*"51h ago"* ]]
}

@test "50h30m is stale under a 50h limit (compared in seconds, not truncated hours)" {
    pushed_seconds_ago next $((50 * 3600 + 1800))
    pushed_hours_ago latest 5
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:next (master): last pushed"*"50h ago (limit 50h)"* ]]
}

@test "one missed nightly (~29h) stays under the default limit" {
    pushed_hours_ago next 29
    pushed_hours_ago latest 29
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

@test "MAX_AGE_HOURS override tightens the limit" {
    pushed_hours_ago next 29
    pushed_hours_ago latest 5
    MAX_AGE_HOURS=24 run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:next (master): last pushed"*"29h ago (limit 24h)"* ]]
}

@test "HTTP 404 -> exit 1 as missing, never fresh" {
    http_status next 404
    pushed_hours_ago latest 5
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:next (master): tag not found on Docker Hub (HTTP 404)"* ]]
}

@test "unexpected HTTP status -> exit 1 as could-not-check" {
    http_status next 429
    pushed_hours_ago latest 5
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:next (master): unexpected HTTP 429 from Docker Hub"* ]]
}

@test "curl-level failure -> exit 1 as could-not-check" {
    curl_fails next 6
    pushed_hours_ago latest 5
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:next (master): Docker Hub request failed (curl exit 6)"* ]]
}

@test "200 without a usable timestamp -> exit 1, never fresh" {
    printf '%s' '{"name":"next"}' > "${MOCK_CURL_DIR}/next.body"
    printf '%s' 'not json' > "${MOCK_CURL_DIR}/latest.body"
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:next (master): could not read a push time"* ]]
    [[ "${output}" == *"::error::openemr/openemr:latest (rel-860): could not read a push time"* ]]
    [[ "${output}" == *"2 of 2 tags"* ]]
}

@test "falls back to last_updated when tag_last_pushed is absent" {
    pushed_hours_ago latest 5
    printf '%s' '{"name":"next","last_updated":"2026-12-12T02:00:00.5Z"}' > "${MOCK_CURL_DIR}/next.body"
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"openemr/openemr:next (master): last pushed 2026-12-12T02:00:00.5Z, 10h ago"* ]]
}

@test "every tag is checked even after an earlier failure" {
    export TARGETS=$'master 8.7.0\nmaster next\nrel-860 latest'
    curl_fails 8.7.0 28
    http_status next 404
    pushed_hours_ago latest 5
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ $(wc -l < "${MOCK_CURL_DIR}/calls.log") -eq 3 ]]
    [[ "${output}" == *"openemr/openemr:latest (rel-860): last pushed"* ]]
    [[ "${output}" == *"::error::2 of 3 tags are stale or could not be checked"* ]]
}

@test "blank lines in TARGETS are ignored" {
    export TARGETS=$'\nmaster next\n\nrel-860 latest\n'
    pushed_hours_ago next 6
    pushed_hours_ago latest 5
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"All 2 tags"* ]]
}

@test "REPO override reaches the Docker Hub URL" {
    export TARGETS="master next"
    pushed_hours_ago next 6
    REPO="someorg/somerepo" run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 0 ]]
    grep -qx 'https://hub.docker.com/v2/repositories/someorg/somerepo/tags/next/' "${MOCK_CURL_DIR}/calls.log"
}

@test "missing TARGETS -> non-zero exit naming the variable" {
    unset TARGETS
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -ne 0 ]]
    [[ "${output}" == *"TARGETS"* ]]
}

@test "TARGETS with only blank lines -> exit 1" {
    export TARGETS=$'\n\n'
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::TARGETS contained no"* ]]
}

@test "malformed TARGETS line -> exit 1 before any request" {
    export TARGETS="master"
    run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::Malformed TARGETS line"* ]]
    [[ ! -s "${MOCK_CURL_DIR}/calls.log" ]]
}

@test "non-numeric, zero, leading-zero or oversized MAX_AGE_HOURS -> exit 1 before any request" {
    for bad in abc 0 08 050 100000 2562047788015216; do
        MAX_AGE_HOURS="${bad}" run bash "${CHECK_FRESHNESS_SCRIPT}"
        [[ ${status} -eq 1 ]]
        [[ "${output}" == *"::error::MAX_AGE_HOURS must be an integer from 1 to 99999 without leading zeros"* ]]
    done
    [[ ! -s "${MOCK_CURL_DIR}/calls.log" ]]
}

@test "largest allowed MAX_AGE_HOURS (99999) is accepted" {
    pushed_hours_ago next 6
    pushed_hours_ago latest 5
    MAX_AGE_HOURS=99999 run bash "${CHECK_FRESHNESS_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"All 2 tags were pushed within 99999h."* ]]
}
