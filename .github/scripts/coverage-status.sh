#!/usr/bin/env bash
#
# Hold Codecov's report on a pull request until its coverage tests finish.
#
# Sets a "ci/coverage-tests" commit status on a pull request's head commit:
# pending while a workflow that uploads coverage is running, success once
# none is. Codecov waits for CI by default (codecov.notify.wait_for_ci), but
# it reads commit statuses only, and GitHub Actions jobs create check runs.
# Without this status it sees no CI at all and reports after the first
# upload, failing pull requests whose coverage hasn't arrived yet.
#
# The "ci/" prefix matters: Codecov ignores a status whose name it doesn't
# recognize as CI.
#
# The status never says failure, because Codecov would then not report. A
# failed or cancelled test run counts as finished, and Codecov reports on
# whatever was uploaded.
#
# Usage
#   coverage-status.sh <sha>   set the status on one commit
#   coverage-status.sh         sweep: release every open pull request whose
#                              status is still pending although its tests
#                              have finished
#
# Inputs (env)
#   REPO              owner/name of the repository
#   GH_TOKEN          read by gh; needs statuses: write, actions: read and
#                     pull-requests: read
#   COMPLETED_RUN_ID  a run known to have finished, in case GitHub's list of
#                     runs doesn't show that yet. Default empty.
#   CODECOV_TRIES     how often to ask Codecov whether it has processed the
#                     uploads before going ahead anyway. Default 15.
#   CODECOV_INTERVAL  seconds between tries. Default 20.
#
# Exit codes
#   0  the status is what it should be
#   1  GitHub could not be read, or a status could not be written

set -euo pipefail

: "${REPO:?REPO must be set to owner/name}"

readonly CONTEXT='ci/coverage-tests'

# Every workflow that uploads coverage for a pull request, by its `name:`.
# Keep in step with the list in .github/workflows/coverage-status.yml.
readonly WORKFLOWS='[
    "Inferno Certification Test",
    "Integration tests",
    "Isolated Tests",
    "Test All Configurations"
]'

# shellcheck disable=SC2016 # GraphQL variables, not shell ones
readonly QUERY='
query($owner: String!, $name: String!, $endCursor: String) {
  repository(owner: $owner, name: $name) {
    pullRequests(states: OPEN, first: 100, after: $endCursor) {
      pageInfo { hasNextPage endCursor }
      nodes {
        headRefOid
        commits(last: 1) { nodes { commit { status { context(name: "ci/coverage-tests") { state } } } } }
      }
    }
  }
}'

failed=0

# Put the state commit $1 should have in `state`: pending while a coverage
# workflow is running on it, success once none is. Empty if the runs can't
# be read.
find_state() {
    local running
    state=''
    # --paginate matters: a commit has more than 30 runs, the default page.
    if ! running=$(gh api --paginate "repos/${REPO}/actions/runs?head_sha=$1&event=pull_request&per_page=100" \
        --jq '.workflow_runs[] | {id, name, status}' |
        jq -r --argjson workflows "${WORKFLOWS}" --arg finished "${COMPLETED_RUN_ID:-}" '
            select(.name | IN($workflows[]))
            | select(.status != "completed" and (.id | tostring) != $finished)
            | .name'); then
        printf 'Could not read the workflow runs of %s\n' "$1" >&2
        failed=1
    elif [[ -n ${running} ]]; then
        state=pending
    else
        state=success
    fi
}

# Wait until Codecov has processed the uploads for commit $1, so its report
# includes the last ones. Codecov can lose an upload, so stop waiting after
# CODECOV_TRIES, and don't wait at all if it can't be asked.
wait_for_codecov() {
    local url="https://api.codecov.io/api/v2/github/${REPO%/*}/repos/${REPO#*/}/commits/$1/uploads/?page_size=500"
    local try unprocessed
    for ((try = 1; try <= ${CODECOV_TRIES:-15}; try++)); do
        unprocessed=$(curl -fsS --max-time 20 "${url}" |
            jq '[.results[] | select(.state == "started")] | length') || return 0
        [[ ${unprocessed} -gt 0 ]] || return 0
        sleep "${CODECOV_INTERVAL:-20}"
    done
}

set_status() {
    local description='Coverage tests finished'
    [[ $2 = success ]] || description='Codecov reports when the coverage tests finish'
    if gh api -X POST "repos/${REPO}/statuses/$1" \
        -f context="${CONTEXT}" -f state="$2" -f description="${description}" >/dev/null; then
        printf '%s: %s\n' "$1" "$2"
    else
        printf 'Could not set the status of %s\n' "$1" >&2
        failed=1
    fi
}

if [[ $# -gt 0 ]]; then
    find_state "$1"
    if [[ ${state} = success ]]; then
        wait_for_codecov "$1"
    fi
    if [[ -n ${state} ]]; then
        set_status "$1" "${state}"
    fi
    exit "${failed}"
fi

pending=$(gh api graphql --paginate -f query="${QUERY}" -f owner="${REPO%/*}" -f name="${REPO#*/}" \
    --jq '.data.repository.pullRequests.nodes[]
        | select(.commits.nodes[0].commit.status.context.state == "PENDING")
        | .headRefOid')
# One unreadable commit doesn't keep the others pending.
for sha in ${pending}; do
    find_state "${sha}"
    if [[ ${state} = success ]]; then
        set_status "${sha}" success
    fi
done
exit "${failed}"
