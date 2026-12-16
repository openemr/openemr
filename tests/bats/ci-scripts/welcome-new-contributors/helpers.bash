# Helpers for BATS tests of .github/scripts/welcome-new-contributors.sh.
#
# Loaded by welcome-new-contributors.bats via `load 'helpers'`. Installs the
# `gh` mock (see gh-mock.sh for its contract) so the script never calls
# GitHub.

__HELPERS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC2034
WELCOME_SCRIPT="$(cd "${__HELPERS_DIR}/../../../.." && pwd)/.github/scripts/welcome-new-contributors.sh"

setup_test_dir() {
    CWD=$(mktemp -d)
    local mock_dir="${CWD}/.mocks"
    mkdir -p "${mock_dir}" "${CWD}/items"
    cp "${__HELPERS_DIR}/gh-mock.sh" "${mock_dir}/gh"
    chmod +x "${mock_dir}/gh"
    export PATH="${mock_dir}:${PATH}"
    export MOCK_DIR="${CWD}"
    cd "${CWD}" || exit 1
    unset GITHUB_ACTIONS DRY_RUN LOOKBACK_HOURS MESSAGE_DIR WELCOME_BOT_LOGIN
    unset MOCK_PULLS MOCK_PRIOR MOCK_INCOMPLETE MOCK_SEARCH_EXIT MOCK_COMMENTS MOCK_POST_EXIT
    export REPO='openemr/openemr'
}

teardown_test_dir() {
    cd / || exit 1
    export PATH="${PATH#"${CWD}/.mocks":}"
    rm -rf "${CWD}"
    unset REPO MOCK_DIR MOCK_PULLS MOCK_PRIOR MOCK_INCOMPLETE MOCK_SEARCH_EXIT MOCK_COMMENTS MOCK_POST_EXIT
}

# Write an item fixture: item <number> <issue|pr> <login> <association> [<user type>].
item() {
    local pull_request=''
    if [[ $2 = pr ]]; then
        pull_request=',"pull_request":{}'
    fi
    printf '{"number":%s,"user":{"login":"%s","type":"%s"},"created_at":"2026-12-15T10:00:00Z","author_association":"%s"%s}' \
        "$1" "$3" "${5:-User}" "$4" "${pull_request}" > "${CWD}/items/$1.json"
}

# Print one pull request list entry created <hours> ago: pull <number> <association> <hours>.
pull() {
    local created
    created=$(jq -nr --argjson h "$3" 'now - $h * 3600 | floor | todate')
    printf '{"number":%s,"created_at":"%s","author_association":"%s"}' "$1" "${created}" "$2"
}

# Print one comment object: comment <login> <body>.
comment() {
    jq -nc --arg login "$1" --arg body "$2" '{user: {login: $login}, body: $body}'
}
