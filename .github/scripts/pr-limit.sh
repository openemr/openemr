#!/usr/bin/env bash
#
# Hold each author to PR_LIMIT open pull requests at a time.
#
# Sweeps every open pull request and sets a "PR limit" commit status on its
# head commit:
#   - success for members, owners, collaborators, bots and the logins in
#     PR_LIMIT_EXEMPT (no limit);
#   - success for pull requests opened before PR_LIMIT_SINCE, which don't
#     count toward anyone's limit;
#   - success for an author's PR_LIMIT oldest other open pull requests,
#     drafts included;
#   - failure for each one after those, with one comment explaining why.
# When one of the author's pull requests is merged or closed, the next sweep
# turns the waiting one green. A status is only written when it changes,
# and a new push leaves the head commit without one until the next sweep.
#
# Inputs (env)
#   REPO            owner/name of the repository
#   GH_TOKEN        read by gh; needs statuses: write, issues: write and
#                   pull-requests: write
#   PR_LIMIT        open pull requests allowed per author. Default 3.
#   PR_LIMIT_SINCE  UTC date (2026-12-18) or time (2026-12-18T15:00:00Z) the
#                   limit started. Pull requests opened before it don't
#                   count. Default empty: every open pull request counts.
#   PR_LIMIT_EXEMPT logins with no limit, separated by spaces. Default empty.
#   DRY_RUN         when true, print each change instead of making it
#   PR_LIMIT_BOT_LOGIN  the account that posts the comment. Default
#                   github-actions[bot].
#
# Exit codes
#   0  every pull request has the status it should have
#   1  the pull requests could not be listed, PR_LIMIT or PR_LIMIT_SINCE is
#      malformed, or at least one status or comment could not be written

set -euo pipefail

readonly CONTEXT='PR limit'
readonly MARKER='<!-- pr-limit -->'
readonly EXEMPT_ASSOCIATIONS='["OWNER","MEMBER","COLLABORATOR"]'

# shellcheck disable=SC2016 # GraphQL variables, not shell ones
readonly QUERY='
query($owner: String!, $name: String!, $endCursor: String) {
  repository(owner: $owner, name: $name) {
    pullRequests(states: OPEN, first: 100, after: $endCursor) {
      pageInfo { hasNextPage endCursor }
      nodes {
        number
        createdAt
        authorAssociation
        author { login __typename }
        headRefOid
        commits(last: 1) { nodes { commit { status { context(name: "PR limit") { state } } } } }
      }
    }
  }
}'

warn() {
    if [[ ${GITHUB_ACTIONS:-} = true ]]; then
        printf '::warning::%s\n' "$1" >&2
    else
        printf 'warning: %s\n' "$1" >&2
    fi
}

# Warn, and make the script exit 1 once every pull request has had its turn.
fail() {
    warn "$1"
    failed=1
}

# Turns the open pull requests into one tab-separated line each:
# number, head sha, author, wanted state, current state ("none" when the head
# commit has no status yet), kind (exempt, before or counted), rank, open
# count. Rank and open count are 0 unless the kind is counted. No field is
# empty, so read -a keeps them in place.
# shellcheck disable=SC2016 # jq variables, not shell ones
readonly DECIDE='
    [.[].data.repository.pullRequests.nodes[]
     | {
         number,
         createdAt,
         sha: .headRefOid,
         login: (.author.login // "ghost"),
         kind: (if .author == null or .author.__typename == "Bot"
                   or (.authorAssociation as $a | $exempt | index($a)) != null
                   or ((.author.login | ascii_downcase) as $l | $logins | index($l)) != null
                then "exempt"
                elif .createdAt < $since then "before"
                else "counted" end),
         current: ((.commits.nodes[0].commit.status.context.state // "none") | ascii_downcase)
       }]
    | (map(select(.kind != "counted")) | map(. + {rank: 0, count: 0}))
      + (map(select(.kind == "counted"))
         | group_by(.login)
         | map(sort_by(.createdAt, .number) as $prs
               | $prs | to_entries
               | map(.value + {rank: (.key + 1), count: ($prs | length)}))
         | add // [])
    | sort_by(.number)[]
    | [.number, .sha, .login,
       (if .rank <= $limit then "success" else "failure" end),
       .current, .kind, .rank, .count]
    | @tsv'

failed=0
commented=0

# Post the over-limit comment on a pull request unless the bot already has.
# Sets commented to 1 when it posts.
comment_once() {
    local repo=$1 number=$2 login=$3 count=$4 limit=$5
    local bot=${PR_LIMIT_BOT_LOGIN:-github-actions[bot]} comments body rc

    commented=0
    if ! comments=$(gh api --paginate --slurp "repos/${repo}/issues/${number}/comments"); then
        fail "Could not read the comments on #${number}."
        return
    fi
    # jq -e exits 1 when no comment has the marker and higher when it can't
    # read them, which must not count as "not commented yet".
    rc=0
    jq -e --arg m "${MARKER}" --arg bot "${bot}" \
        'any(.[][]; .user.login == $bot and (.body | contains($m)))' <<< "${comments}" > /dev/null || rc=$?
    if (( rc == 0 )); then
        return
    fi
    if (( rc != 1 )); then
        fail "Could not read the comments on #${number}."
        return
    fi
    body="${MARKER}
Thanks for this pull request, @${login}. Each author can have ${limit} open pull requests here at a time, and you have ${count}, so this one waits its turn: the **${CONTEXT}** check stays red until one of your others is merged or closed, then turns green on its own within about half an hour. You can keep pushing to this branch meanwhile.

The limit keeps the review queue moving for everyone. See CONTRIBUTING.md."
    if ! gh api "repos/${repo}/issues/${number}/comments" -f body="${body}" > /dev/null; then
        fail "Could not comment on #${number}."
        return
    fi
    commented=1
}

# Bring one pull request's status to the state it should have.
apply() {
    local repo=$1 limit=$2 number=$3 sha=$4 login=$5 want=$6 current=$7 kind=$8 rank=$9 count=${10}
    local description note

    if [[ ${want} = "${current}" ]]; then
        return
    fi
    if [[ ${kind} = exempt ]]; then
        description='No limit for this author'
        note="exempt, ${login}"
    elif [[ ${kind} = before ]]; then
        description='Opened before the limit started'
        note="opened before the limit, ${login}"
    elif [[ ${want} = success ]]; then
        description="Within the limit of ${limit} open pull requests per author"
        note="${rank} of ${count} open by ${login}"
    else
        description="Over the limit of ${limit} open pull requests per author"
        note="${rank} of ${count} open by ${login}, limit ${limit}"
    fi

    if [[ ${DRY_RUN:-} = true ]]; then
        printf '#%s: would set %s (%s)\n' "${number}" "${want}" "${note}"
        return
    fi
    if ! gh api "repos/${repo}/statuses/${sha}" -f state="${want}" -f context="${CONTEXT}" \
        -f description="${description}" > /dev/null; then
        fail "Could not set the status on #${number}."
        return
    fi
    if [[ ${want} = failure ]]; then
        comment_once "${repo}" "${number}" "${login}" "${count}" "${limit}"
        if (( commented )); then
            note+=', commented'
        fi
    fi
    printf '#%s: %s (%s)\n' "${number}" "${want}" "${note}"
}

main() {
    local repo=${REPO:?REPO must be set (owner/name)}
    local limit=${PR_LIMIT:-3} since=${PR_LIMIT_SINCE:-}
    local pulls decisions line logins

    if [[ ! ${limit} =~ ^[1-9][0-9]*$ ]]; then
        warn "PR_LIMIT must be a positive number, not ${limit}."
        exit 1
    fi
    # createdAt is always YYYY-MM-DDTHH:MM:SSZ, so these compare as strings.
    if [[ -n ${since} && ! ${since} =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}(T[0-9]{2}:[0-9]{2}:[0-9]{2}Z)?$ ]]; then
        warn "PR_LIMIT_SINCE must look like 2026-12-18 or 2026-12-18T15:00:00Z, not ${since}."
        exit 1
    fi
    logins=$(jq -cn --arg list "${PR_LIMIT_EXEMPT:-}" '$list | ascii_downcase | [splits(" +") | select(. != "")]')
    if ! pulls=$(gh api graphql --paginate --slurp -f query="${QUERY}" \
        -F owner="${repo%%/*}" -F name="${repo#*/}"); then
        warn 'Could not list the open pull requests.'
        exit 1
    fi
    if ! decisions=$(jq -r --argjson limit "${limit}" --argjson exempt "${EXEMPT_ASSOCIATIONS}" \
        --argjson logins "${logins}" --arg since "${since}" "${DECIDE}" <<< "${pulls}"); then
        warn 'Could not read the open pull requests.'
        exit 1
    fi

    if [[ -z ${decisions} ]]; then
        printf 'No open pull requests.\n'
        exit 0
    fi
    while IFS=$'\t' read -r -a line; do
        apply "${repo}" "${limit}" "${line[@]}"
    done <<< "${decisions}"
    exit "${failed}"
}

main "$@"
