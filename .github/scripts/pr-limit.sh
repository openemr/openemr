#!/usr/bin/env bash
#
# Hold each author to PR_LIMIT open pull requests at a time.
#
# Sweeps every open pull request and sets a "PR limit" commit status on its
# head commit:
#   - success for members, owners, collaborators, bots, the logins in
#     PR_LIMIT_EXEMPT and authors with more than PR_LIMIT_MERGES pull
#     requests merged in the last 365 days (no limit);
#   - success for pull requests opened before PR_LIMIT_SINCE, which don't
#     count toward anyone's limit;
#   - success for an author's PR_LIMIT oldest other open pull requests,
#     drafts included;
#   - failure for each one after those, with one comment explaining why.
# When one of the author's pull requests is merged or closed, the next sweep
# turns the waiting one green. A status is only written when it changes,
# and a new push leaves the head commit without one until the next sweep.
# The merge record is only looked up for authors who are over the limit. The
# comment is posted before the failure status, so if it can't be posted the
# status stays as it was and the next sweep tries both again.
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
#   PR_LIMIT_MERGES authors with more than this many pull requests merged in
#                   the last 365 days have no limit. Default 5; 0 turns the
#                   lookup off.
#   DRY_RUN         when true, print each change instead of making it
#   PR_LIMIT_BOT_LOGIN  the account that posts the comment. Default
#                   github-actions[bot].
#
# Exit codes
#   0  every pull request has the status it should have
#   1  the pull requests or an author's merge record could not be read (and
#      nothing was written), a setting is malformed, or at least one status
#      or comment could not be written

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
# A commit status belongs to the head commit, not the pull request, so open
# pull requests that share a head (one branch against two base branches) are
# one piece of work: an author's shared head counts once, and every pull
# request on it takes the verdict of the oldest one.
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
    # The oldest pull request on a head decides whether the head counts at all.
    | group_by(.sha)
    | map(sort_by(.createdAt, .number) | .[0].kind as $kind | map(. + {kind: $kind}))
    | add // []
    | (map(select(.kind != "counted")) | map(. + {rank: 0, count: 0}))
      + (map(select(.kind == "counted"))
         | group_by(.login)
         | map(. as $prs
               | ($prs | group_by(.sha)
                  | map({sha: .[0].sha, first: (map(.createdAt) | min), number: (map(.number) | min)})
                  | sort_by(.first, .number)
                  | map(.sha)) as $heads
               | $prs | map(. as $pr | . + {rank: (($heads | index($pr.sha)) + 1), count: ($heads | length)}))
         | add // [])
    | group_by(.sha)
    | map(sort_by(.createdAt, .number) | .[0] as $oldest
          | map(. + {kind: $oldest.kind, rank: $oldest.rank, count: $oldest.count}))
    | add // []
    | sort_by(.number)[]
    | [.number, .sha, .login,
       (if .rank <= $limit then "success" else "failure" end),
       .current, .kind, .rank, .count]
    | @tsv'

# shellcheck disable=SC2016 # GraphQL variables, not shell ones
readonly MERGED_QUERY='query($q: String!) { search(query: $q, type: ISSUE, first: 1) { issueCount } }'

failed=0
comment_state=''

# Post the over-limit comment on a pull request unless the bot already has.
# Sets comment_state to posted, present (already there) or failed.
comment_once() {
    local repo=$1 number=$2 login=$3 count=$4 limit=$5
    local bot=${PR_LIMIT_BOT_LOGIN:-github-actions[bot]} comments body rc

    comment_state=failed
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
        comment_state=present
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
    comment_state=posted
}

# Bring one pull request's status to the state it should have.
apply() {
    local repo=$1 limit=$2 number=$3 sha=$4 login=$5 want=$6 current=$7 kind=$8 rank=$9 count=${10}
    local description note

    if [[ ${want} = "${current}" ]]; then
        # Pull requests on one head share its status, so the status can be red
        # already while this one's comment is still missing.
        if [[ ${want} = failure && ${DRY_RUN:-} != true ]]; then
            comment_once "${repo}" "${number}" "${login}" "${count}" "${limit}"
            if [[ ${comment_state} = posted ]]; then
                printf '#%s: failure (%s of %s open by %s, limit %s, commented)\n' "${number}" "${rank}" "${count}" "${login}" "${limit}"
            fi
        fi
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
    if [[ ${want} = failure ]]; then
        comment_once "${repo}" "${number}" "${login}" "${count}" "${limit}"
        if [[ ${comment_state} = failed ]]; then
            return
        fi
        if [[ ${comment_state} = posted ]]; then
            note+=', commented'
        fi
    fi
    if ! gh api "repos/${repo}/statuses/${sha}" -f state="${want}" -f context="${CONTEXT}" \
        -f description="${description}" > /dev/null; then
        fail "Could not set the status on #${number}."
        return
    fi
    printf '#%s: %s (%s)\n' "${number}" "${want}" "${note}"
}

main() {
    local repo=${REPO:?REPO must be set (owner/name)}
    local limit=${PR_LIMIT:-3} since=${PR_LIMIT_SINCE:-} merges=${PR_LIMIT_MERGES:-5}
    local pulls decisions line logins over login result count cutoff

    if [[ ! ${limit} =~ ^[1-9][0-9]*$ ]]; then
        warn "PR_LIMIT must be a positive number, not ${limit}."
        exit 1
    fi
    # createdAt is always YYYY-MM-DDTHH:MM:SSZ, so these compare as strings.
    if [[ -n ${since} && ! ${since} =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}(T[0-9]{2}:[0-9]{2}:[0-9]{2}Z)?$ ]]; then
        warn "PR_LIMIT_SINCE must look like 2026-12-18 or 2026-12-18T15:00:00Z, not ${since}."
        exit 1
    fi
    # No leading zeros: bash arithmetic would read 08 as bad octal.
    if [[ ! ${merges} =~ ^(0|[1-9][0-9]*)$ ]]; then
        warn "PR_LIMIT_MERGES must be a number, not ${merges}."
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

    # Authors over the limit with a merge record get no limit after all.
    over=$(awk -F'\t' '$4 == "failure" {print $3}' <<< "${decisions}" | sort -u)
    if (( merges > 0 )) && [[ -n ${over} ]]; then
        cutoff=$(jq -nr 'now - 365 * 86400 | strftime("%Y-%m-%dT%H:%M:%SZ")')
        while read -r login; do
            if ! result=$(gh api graphql -f query="${MERGED_QUERY}" \
                -f q="repo:${repo} is:pr is:merged author:${login} merged:>=${cutoff}") \
                || ! count=$(jq -er '.data.search.issueCount' <<< "${result}"); then
                warn "Could not read the merge record of ${login}."
                exit 1
            fi
            if (( count > merges )); then
                printf '%s: no limit, %s pull requests merged since %s\n' "${login}" "${count}" "${cutoff}"
                logins=$(jq -c --arg l "${login}" '. + [$l | ascii_downcase]' <<< "${logins}")
            fi
        done <<< "${over}"
        decisions=$(jq -r --argjson limit "${limit}" --argjson exempt "${EXEMPT_ASSOCIATIONS}" \
            --argjson logins "${logins}" --arg since "${since}" "${DECIDE}" <<< "${pulls}")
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
