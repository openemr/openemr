#!/usr/bin/env bash
#
# Mock `gh` for BATS tests of welcome-new-contributors.sh.
#
# The script makes five kinds of call:
#   gh api --paginate --slurp repos/<repo>/pulls?state=open&...
#   gh api repos/<repo>/issues/<n>
#   gh api -X GET search/issues -f q=<query>
#   gh api --paginate --slurp repos/<repo>/issues/<n>/comments
#   gh api repos/<repo>/issues/<n>/comments -f body=<body>
#
# Env-var contract (MOCK_DIR is required):
#
#   MOCK_DIR           items/<n>.json holds the issue or pull request <n>;
#                      a missing file is a 404. The mock appends each search
#                      query to search.log and writes each posted comment
#                      body to posted/<n>.md.
#   MOCK_PULLS         JSON printed for the pull request list, already in
#                      --slurp shape (an array of pages). Default [[]].
#   MOCK_PRIOR         total_count printed for the search. Default 0.
#   MOCK_INCOMPLETE    incomplete_results printed for the search.
#                      Default false.
#   MOCK_SEARCH_EXIT   exit code for the search. Default 0.
#   MOCK_COMMENTS      JSON printed for the comments read, already in
#                      --slurp shape (an array of pages). Default [[]].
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
path='' query='' body='' is_post=false
while (( $# > 0 )); do
    case $1 in
        -X) shift ;;
        -f)
            shift
            case $1 in
                q=*) query=${1#q=} ;;
                body=*) body=${1#body=}; is_post=true ;;
                *) echo "gh-mock: unsupported field: $1" >&2; exit 2 ;;
            esac
            ;;
        --*) ;;
        *) path=$1 ;;
    esac
    shift
done

case ${path} in
    repos/*/pulls\?*)
        printf '%s\n' "${MOCK_PULLS:-[[]]}"
        ;;
    search/issues)
        printf '%s\n' "${query}" >> "${mock_dir}/search.log"
        if (( ${MOCK_SEARCH_EXIT:-0} != 0 )); then
            echo 'gh: Validation Failed (HTTP 422)' >&2
            exit "${MOCK_SEARCH_EXIT}"
        fi
        printf '{"total_count":%s,"incomplete_results":%s}\n' "${MOCK_PRIOR:-0}" "${MOCK_INCOMPLETE:-false}"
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
            printf '%s\n' "${MOCK_COMMENTS:-[[]]}"
        fi
        ;;
    repos/*/issues/*)
        number=${path##*/}
        if [[ ! -f ${mock_dir}/items/${number}.json ]]; then
            echo 'gh: Not Found (HTTP 404)' >&2
            exit 1
        fi
        cat "${mock_dir}/items/${number}.json"
        ;;
    *)
        echo "gh-mock: unsupported path: ${path}" >&2
        exit 2
        ;;
esac
