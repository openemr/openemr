#!/usr/bin/env bash
#
# Welcome people on their first issue and their first pull request.
#
# With issue or pull request numbers as arguments, consider each of them.
# With none, sweep the open pull requests created in the last
# LOOKBACK_HOURS. An item gets the welcome from .github/welcome/ when all
# of these hold:
#   - a person, not a bot, opened it;
#   - the author has never committed to the repository (their
#     author_association is FIRST_TIMER, FIRST_TIME_CONTRIBUTOR or NONE);
#   - the author opened no earlier item of the same kind here, so a first
#     pull request is welcomed even after earlier issues;
#   - no earlier run already welcomed it (a marker in a comment by
#     WELCOME_BOT_LOGIN; the same marker from anyone else doesn't count).
#
# Inputs (env)
#   REPO            owner/name of the repository
#   GH_TOKEN        read by gh; needs issues: write and pull-requests: write
#   LOOKBACK_HOURS  sweep window in hours. Default 3, so a late or skipped
#                   scheduled run doesn't miss anything.
#   MESSAGE_DIR     directory holding issue.md and pr.md. Default
#                   .github/welcome next to this script.
#   DRY_RUN         when true, print each welcome instead of posting it
#   WELCOME_BOT_LOGIN  the account that posts the welcome. Default
#                   github-actions[bot].
#
# Exit codes
#   0  every item was welcomed or skipped
#   1  at least one item could not be read or commented on, or a
#      number was not a number

set -euo pipefail

readonly MARKER='<!-- welcome-new-contributors -->'
readonly NEW_ASSOCIATIONS='["FIRST_TIMER","FIRST_TIME_CONTRIBUTOR","NONE"]'

failed=0

warn() {
    if [[ ${GITHUB_ACTIONS:-} = true ]]; then
        printf '::warning::%s\n' "$1" >&2
    else
        printf 'warning: %s\n' "$1" >&2
    fi
}

# Warn, and make the script exit 1 once every item has had its turn.
fail() {
    warn "$1"
    failed=1
}

# Welcome one issue or pull request if it is its author's first.
welcome() {
    local repo=$1 number=$2 message_dir=$3
    local item fields login user_type kind created association search prior comments template body
    local bot=${WELCOME_BOT_LOGIN:-github-actions[bot]}

    if [[ ! ${number} =~ ^[0-9]+$ ]]; then
        fail "Not an issue or pull request number: ${number}"
        return
    fi
    if ! item=$(gh api "repos/${repo}/issues/${number}"); then
        fail "Could not read #${number}."
        return
    fi
    fields=$(jq -r '[.user.login, .user.type, (if .pull_request then "pr" else "issue" end),
        .created_at, .author_association] | @tsv' <<< "${item}")
    IFS=$'\t' read -r login user_type kind created association <<< "${fields}"

    if [[ ${user_type} = Bot ]]; then
        printf '#%s: skipped, %s is a bot\n' "${number}" "${login}"
        return
    fi
    if ! jq -e --arg a "${association}" 'index($a)' <<< "${NEW_ASSOCIATIONS}" > /dev/null; then
        printf '#%s: skipped, %s is %s\n' "${number}" "${login}" "${association}"
        return
    fi

    if ! search=$(gh api -X GET search/issues \
        -f q="repo:${repo} is:${kind} author:${login} created:<${created}"); then
        fail "Could not search the earlier items of ${login}."
        return
    fi
    # A timed-out search can return a partial count, so treat it as unknown.
    if ! prior=$(jq -er 'select(.incomplete_results | not) | .total_count' <<< "${search}"); then
        fail "The search for earlier items of ${login} was incomplete."
        return
    fi
    if (( prior > 0 )); then
        printf '#%s: skipped, %s opened %s earlier %s(s)\n' "${number}" "${login}" "${prior}" "${kind/#pr/pull request}"
        return
    fi

    if ! comments=$(gh api --paginate --slurp "repos/${repo}/issues/${number}/comments"); then
        fail "Could not read the comments on #${number}."
        return
    fi
    if jq -e --arg m "${MARKER}" --arg bot "${bot}" \
        'any(.[][]; .user.login == $bot and (.body | contains($m)))' <<< "${comments}" > /dev/null; then
        printf '#%s: skipped, already welcomed\n' "${number}"
        return
    fi

    template=$(< "${message_dir}/${kind}.md")
    body=$(printf '%s\n%s' "${MARKER}" "${template//'{author}'/${login}}")
    if [[ ${DRY_RUN:-} = true ]]; then
        printf '#%s: would welcome %s with:\n%s\n' "${number}" "${login}" "${body}"
        return
    fi
    if ! gh api "repos/${repo}/issues/${number}/comments" -f body="${body}" > /dev/null; then
        fail "Could not comment on #${number}."
        return
    fi
    printf '#%s: welcomed %s\n' "${number}" "${login}"
}

main() {
    local repo=${REPO:?REPO must be set (owner/name)}
    local hours=${LOOKBACK_HOURS:-3}
    local script_dir
    script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
    local message_dir=${MESSAGE_DIR:-${script_dir}/../welcome}
    local numbers=("$@") number pulls recent

    if (( ${#numbers[@]} == 0 )); then
        if ! pulls=$(gh api --paginate --slurp "repos/${repo}/pulls?state=open&sort=created&direction=desc&per_page=100"); then
            warn 'Could not list the open pull requests.'
            exit 1
        fi
        # Keep those created in the lookback window by authors who have
        # never committed here.
        recent=$(jq -r --argjson hours "${hours}" --argjson new "${NEW_ASSOCIATIONS}" '
            .[][]
            | select((.created_at | fromdateiso8601) >= (now - $hours * 3600))
            | select(.author_association as $a | $new | index($a))
            | .number' <<< "${pulls}")
        if [[ -n ${recent} ]]; then
            mapfile -t numbers <<< "${recent}"
        fi
    fi

    for number in "${numbers[@]}"; do
        welcome "${repo}" "${number}" "${message_dir}"
    done
    exit "${failed}"
}

main "$@"
