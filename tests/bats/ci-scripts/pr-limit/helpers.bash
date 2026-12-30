# Helpers for BATS tests of .github/scripts/pr-limit.sh.
#
# Loaded by pr-limit.bats via `load 'helpers'`. Installs the `gh` mock (see
# gh-mock.sh for its contract) so the script never calls GitHub.

__HELPERS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC2034
PR_LIMIT_SCRIPT="$(cd "${__HELPERS_DIR}/../../../.." && pwd)/.github/scripts/pr-limit.sh"

setup_test_dir() {
    CWD=$(mktemp -d)
    local mock_dir="${CWD}/.mocks"
    mkdir -p "${mock_dir}"
    cp "${__HELPERS_DIR}/gh-mock.sh" "${mock_dir}/gh"
    chmod +x "${mock_dir}/gh"
    export PATH="${mock_dir}:${PATH}"
    export MOCK_DIR="${CWD}"
    cd "${CWD}" || exit 1
    unset GITHUB_ACTIONS DRY_RUN PR_LIMIT PR_LIMIT_SINCE PR_LIMIT_EXEMPT PR_LIMIT_MERGES PR_LIMIT_BOT_LOGIN
    unset MOCK_PULLS MOCK_GRAPHQL_EXIT MOCK_MERGED MOCK_SEARCH_EXIT MOCK_STATUS_EXIT MOCK_COMMENTS MOCK_COMMENTS_EXIT MOCK_POST_EXIT
    export REPO='openemr/openemr'
}

teardown_test_dir() {
    cd / || exit 1
    export PATH="${PATH#"${CWD}/.mocks":}"
    rm -rf "${CWD}"
    unset REPO MOCK_DIR MOCK_PULLS MOCK_GRAPHQL_EXIT MOCK_MERGED MOCK_SEARCH_EXIT MOCK_STATUS_EXIT MOCK_COMMENTS MOCK_COMMENTS_EXIT MOCK_POST_EXIT
}

# Print one pull request node:
# pr <number> <login> <association> <created day> [<current state>] [<author type>].
# The head sha is sha<number>; the created time is noon UTC on the given day.
pr() {
    jq -nc --argjson n "$1" --arg login "$2" --arg assoc "$3" --arg day "$4" \
        --arg state "${5:-}" --arg type "${6:-User}" '{
            number: $n,
            createdAt: "\($day)T12:00:00Z",
            authorAssociation: $assoc,
            author: {login: $login, __typename: $type},
            headRefOid: "sha\($n)",
            commits: {nodes: [{commit: {status: (if $state == "" then null
                else {context: {state: $state}} end)}}]}
        }'
}

# Print GraphQL pages in --slurp shape, one page per argument; each argument
# is a comma-separated list of nodes from pr().
pages() {
    local page out=''
    for page in "$@"; do
        out+="${out:+,}{\"data\":{\"repository\":{\"pullRequests\":{\"nodes\":[${page}]}}}}"
    done
    printf '[%s]' "${out}"
}

# Print one comment object: comment <login> <body>.
comment() {
    jq -nc --arg login "$1" --arg body "$2" '{user: {login: $login}, body: $body}'
}
