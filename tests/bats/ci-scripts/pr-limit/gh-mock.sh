#!/usr/bin/env bash
#
# Mock `gh` for BATS tests of pr-limit.sh.
#
# The script makes five kinds of call:
#   gh api graphql --paginate --slurp -f query=<query> -F owner=<o> -F name=<n>
#   gh api graphql -f query=<query> -f q=<search>
#   gh api repos/<repo>/statuses/<sha> -f state=<s> -f context=<c> -f description=<d>
#   gh api --paginate --slurp repos/<repo>/issues/<n>/comments
#   gh api repos/<repo>/issues/<n>/comments -f body=<body>
#
# Env-var contract (MOCK_DIR is required):
#
#   MOCK_DIR           the mock appends "<sha> <state> <description>" to
#                      statuses.log for each status written, and writes each
#                      posted comment body to posted/<n>.md. It writes the
#                      owner and name of the GraphQL call to graphql.log.
#   MOCK_PULLS         JSON printed for the GraphQL call, already in --slurp
#                      shape (an array of pages). Default: one empty page.
#   MOCK_GRAPHQL_EXIT  exit code for the GraphQL call. Default 0.
#   MOCK_MERGED        JSON object of login -> merged pull request count
#                      printed for the search; the mock appends each search
#                      to search.log. Missing logins count 0. Default {}.
#   MOCK_SEARCH_EXIT   exit code for the search. Default 0.
#   MOCK_STATUS_EXIT   exit code for writing a status. Default 0.
#   MOCK_COMMENTS      JSON printed for the comments read, already in
#                      --slurp shape (an array of pages). Default [[]].
#   MOCK_COMMENTS_EXIT exit code for the comments read. Default 0.
#   MOCK_POST_EXIT     exit code for the comment post. Default 0.
#
# Anything else fails loudly so a script change that adds calls shows up.

set -euo pipefail

if [[ ${1:-} != api ]]; then
    echo "gh-mock: unsupported verb: ${1:-}" >&2
    exit 2
fi
shift

mock_dir=${MOCK_DIR:?MOCK_DIR must be set}
path='' body='' state='' description='' owner='' name='' search='' is_post=false
while (( $# > 0 )); do
    case $1 in
        -f | -F)
            shift
            case $1 in
                query=*) ;;
                q=*) search=${1#q=} ;;
                owner=*) owner=${1#owner=} ;;
                name=*) name=${1#name=} ;;
                body=*) body=${1#body=}; is_post=true ;;
                state=*) state=${1#state=} ;;
                context=*) ;;
                description=*) description=${1#description=} ;;
                *) echo "gh-mock: unsupported field: $1" >&2; exit 2 ;;
            esac
            ;;
        --*) ;;
        *) path=$1 ;;
    esac
    shift
done

case ${path} in
    graphql)
        if [[ -n ${search} ]]; then
            printf '%s\n' "${search}" >> "${mock_dir}/search.log"
            if (( ${MOCK_SEARCH_EXIT:-0} != 0 )); then
                echo 'gh: Something went wrong (HTTP 502)' >&2
                exit "${MOCK_SEARCH_EXIT}"
            fi
            login=${search#*author:}
            login=${login%% *}
            jq -nc --argjson merged "${MOCK_MERGED:-"{}"}" --arg l "${login}" \
                '{data: {search: {issueCount: ($merged[$l] // 0)}}}'
            exit 0
        fi
        printf '%s %s\n' "${owner}" "${name}" >> "${mock_dir}/graphql.log"
        if (( ${MOCK_GRAPHQL_EXIT:-0} != 0 )); then
            echo 'gh: Something went wrong (HTTP 502)' >&2
            exit "${MOCK_GRAPHQL_EXIT}"
        fi
        empty='[{"data":{"repository":{"pullRequests":{"nodes":[]}}}}]'
        printf '%s\n' "${MOCK_PULLS:-${empty}}"
        ;;
    repos/*/statuses/*)
        if (( ${MOCK_STATUS_EXIT:-0} != 0 )); then
            echo 'gh: Resource not accessible by integration (HTTP 403)' >&2
            exit "${MOCK_STATUS_EXIT}"
        fi
        printf '%s %s %s\n' "${path##*/}" "${state}" "${description}" >> "${mock_dir}/statuses.log"
        echo '{}'
        ;;
    repos/*/issues/*/comments)
        number=${path%/comments}
        number=${number##*/}
        if [[ ${is_post} = true ]]; then
            if (( ${MOCK_POST_EXIT:-0} != 0 )); then
                echo 'gh: Resource not accessible by integration (HTTP 403)' >&2
                exit "${MOCK_POST_EXIT}"
            fi
            mkdir -p "${mock_dir}/posted"
            printf '%s' "${body}" > "${mock_dir}/posted/${number}.md"
            echo '{}'
        else
            if (( ${MOCK_COMMENTS_EXIT:-0} != 0 )); then
                echo 'gh: Not Found (HTTP 404)' >&2
                exit "${MOCK_COMMENTS_EXIT}"
            fi
            printf '%s\n' "${MOCK_COMMENTS:-[[]]}"
        fi
        ;;
    *)
        echo "gh-mock: unsupported path: ${path}" >&2
        exit 2
        ;;
esac
