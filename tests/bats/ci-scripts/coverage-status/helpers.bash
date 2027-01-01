# Helpers for BATS tests of .github/scripts/coverage-status.sh.
#
# Loaded by coverage-status.bats via `load 'helpers'`. Puts `gh` and `curl`
# mocks first on PATH, so the script never calls GitHub or Codecov.
#
# The mocks read their answers from files in MOCK_DIR:
#   runs-<sha>.json   the workflow runs of a commit; the call fails without it
#   pulls.json        the GraphQL answer to the sweep
#   uploads-<n>.json  Codecov's answer to the nth call; the call fails without it
# and append each status they are asked to set to statuses.log.

__HELPERS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
__REPO_ROOT="$(cd "${__HELPERS_DIR}/../../../.." && pwd)"
# shellcheck disable=SC2034
COVERAGE_STATUS_SCRIPT="${__REPO_ROOT}/.github/scripts/coverage-status.sh"
# shellcheck disable=SC2034
COVERAGE_STATUS_WORKFLOW="${__REPO_ROOT}/.github/workflows/coverage-status.yml"

setup_test_dir() {
    MOCK_DIR=$(mktemp -d)
    export MOCK_DIR
    mkdir "${MOCK_DIR}/bin"
    cat > "${MOCK_DIR}/bin/gh" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
args="$*"
jq_filter=.
fields=()
while [[ $# -gt 0 ]]; do
    case "$1" in
        --jq) jq_filter=$2; shift ;;
        -f) fields+=("$2"); shift ;;
    esac
    shift
done
case "${args}" in
    *'/statuses/'*)
        [[ -z ${MOCK_STATUS_EXIT:-} ]] || exit "${MOCK_STATUS_EXIT}"
        sha=${args#*/statuses/}
        printf '%s %s %s\n' "${sha%% *}" "${fields[0]}" "${fields[1]}" >> "${MOCK_DIR}/statuses.log"
        ;;
    *'head_sha='*)
        [[ ${args} = *'--paginate'* ]] || exit 9
        sha=${args#*head_sha=}
        jq -r "${jq_filter}" "${MOCK_DIR}/runs-${sha%%&*}.json"
        ;;
    *graphql*) jq -r "${jq_filter}" "${MOCK_DIR}/pulls.json" ;;
    *) exit 9 ;;
esac
MOCK
    cat > "${MOCK_DIR}/bin/curl" <<'MOCK'
#!/usr/bin/env bash
echo call >> "${MOCK_DIR}/curl.log"
n=$(grep -c call "${MOCK_DIR}/curl.log")
cat "${MOCK_DIR}/uploads-${n}.json" 2>/dev/null || exit 22
MOCK
    chmod +x "${MOCK_DIR}/bin/gh" "${MOCK_DIR}/bin/curl"
    export PATH="${MOCK_DIR}/bin:${PATH}"
    export REPO='openemr/openemr' CODECOV_INTERVAL=0 CODECOV_TRIES=3
    unset COMPLETED_RUN_ID MOCK_STATUS_EXIT
}

teardown_test_dir() {
    export PATH="${PATH#"${MOCK_DIR}/bin:"}"
    rm -rf "${MOCK_DIR}"
}

# runs <sha> [<id> <name> <status>]...
runs() {
    local file="${MOCK_DIR}/runs-$1.json" list='[]'
    shift
    while [[ $# -gt 0 ]]; do
        list=$(jq -c --argjson id "$1" --arg name "$2" --arg status "$3" \
            '. + [{id: $id, name: $name, status: $status}]' <<< "${list}")
        shift 3
    done
    jq -n --argjson runs "${list}" '{workflow_runs: $runs}' > "${file}"
}

# uploads <call number> <state>...
uploads() {
    local file="${MOCK_DIR}/uploads-$1.json"
    shift
    jq -n '{results: [$ARGS.positional[] | {state: .}]}' --args "$@" > "${file}"
}

# pulls [<sha> <status state, or "none">]...
pulls() {
    local list='[]'
    while [[ $# -gt 0 ]]; do
        list=$(jq -c --arg sha "$1" --arg state "$2" '. + [{headRefOid: $sha, commits: {nodes: [{commit:
            {status: (if $state == "none" then null else {context: {state: $state}} end)}}]}}]' <<< "${list}")
        shift 2
    done
    jq -n --argjson nodes "${list}" '{data: {repository: {pullRequests: {nodes: $nodes}}}}' > "${MOCK_DIR}/pulls.json"
}

statuses() {
    cat "${MOCK_DIR}/statuses.log" 2>/dev/null || true
}
