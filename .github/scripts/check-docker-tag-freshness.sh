#!/usr/bin/env bash
#
# Check that every production Docker Hub tag was republished recently.
#
# docker-release-orchestrator.yml rebuilds every row of
# .github/release-targets.yml nightly, but it only dispatches
# docker-build-release.yml and never waits on the result, so its green
# run says nothing about whether a tag was actually published. This
# script checks the outcome instead: how long ago each tag was last
# pushed. A tag older than MAX_AGE_HOURS means that row's nightly build
# has failed (or not run) for about two nights in a row. See G57 in
# docs/release-mechanism-gaps.md and openemr/openemr#15932.
#
# Called from docker-tag-freshness.yml, which builds TARGETS from
# release-targets.yml.
#
# Inputs (env)
#   TARGETS        required. Newline-separated "<branch> <tag>" pairs,
#                  e.g. "master next\nrel-860 latest".
#   MAX_AGE_HOURS  optional, default 50. Two missed nightlies make a tag
#                  about 53h old at a midday check; one missed nightly
#                  (about 29h) stays under the threshold, so a single
#                  transient failure doesn't alert.
#   REPO           optional, default "openemr/openemr".
#   NOW_EPOCH      optional, default `date +%s`. Test seam.
#   REPORT_FILE    optional. Markdown report (a table of every tag plus
#                  the stale/unknown list) is written here. Default: no
#                  report file.
#
# Stdout
#   One line per tag, `::error::` annotations for stale, missing or
#   unreadable tags.
#
# Exit codes
#   0   every tag was pushed within MAX_AGE_HOURS
#   1   at least one tag is stale, missing (404), or could not be read
#       (curl failure, unexpected HTTP status, unreadable timestamp).
#       Fail loud: a Docker Hub outage is reported, never read as "fresh".

set -euo pipefail

: "${TARGETS:?TARGETS must be set (newline-separated \"<branch> <tag>\" pairs)}"
MAX_AGE_HOURS="${MAX_AGE_HOURS:-50}"
REPO="${REPO:-openemr/openemr}"
NOW_EPOCH="${NOW_EPOCH:-$(date +%s)}"
REPORT_FILE="${REPORT_FILE:-}"

# No leading zeros: bash arithmetic reads "08" as invalid octal and "050"
# as 40, which would silently change the limit. At most 5 digits (about
# 11 years) so the multiply by 3600 below cannot overflow.
if ! [[ "${MAX_AGE_HOURS}" =~ ^[1-9][0-9]{0,4}$ ]]; then
    echo "::error::MAX_AGE_HOURS must be an integer from 1 to 99999 without leading zeros, got '${MAX_AGE_HOURS}'"
    exit 1
fi
max_age_seconds=$((MAX_AGE_HOURS * 3600))

body_file=$(mktemp)
trap 'rm -f "${body_file}"' EXIT

rows=()
problems=()
checked=0

while read -r branch tag extra; do
    [[ -z "${branch}" ]] && continue
    if [[ -z "${tag}" || -n "${extra}" ]]; then
        echo "::error::Malformed TARGETS line '${branch} ${tag} ${extra}' (expected \"<branch> <tag>\")"
        exit 1
    fi
    checked=$((checked + 1))
    url="https://hub.docker.com/v2/repositories/${REPO}/tags/${tag}/"

    curl_exit=0
    http_code=$(curl --connect-timeout 10 --max-time 30 -sS \
        -o "${body_file}" -w '%{http_code}' "${url}") || curl_exit=$?

    if [[ "${curl_exit}" -ne 0 ]]; then
        echo "::error::${REPO}:${tag} (${branch}): Docker Hub request failed (curl exit ${curl_exit})"
        rows+=("| \`${branch}\` | \`${tag}\` | ? | could not check (curl exit ${curl_exit}) |")
        problems+=("\`${tag}\` (${branch}): could not check, curl exit ${curl_exit}")
        continue
    fi
    if [[ "${http_code}" == "404" ]]; then
        echo "::error::${REPO}:${tag} (${branch}): tag not found on Docker Hub (HTTP 404)"
        rows+=("| \`${branch}\` | \`${tag}\` | — | missing (HTTP 404) |")
        problems+=("\`${tag}\` (${branch}): missing on Docker Hub")
        continue
    fi
    if [[ "${http_code}" != "200" ]]; then
        echo "::error::${REPO}:${tag} (${branch}): unexpected HTTP ${http_code} from Docker Hub"
        rows+=("| \`${branch}\` | \`${tag}\` | ? | could not check (HTTP ${http_code}) |")
        problems+=("\`${tag}\` (${branch}): could not check, HTTP ${http_code}")
        continue
    fi

    # tag_last_pushed is the push time; last_updated is the fallback for
    # older API responses. Drop fractional seconds so fromdateiso8601
    # accepts the value.
    pushed=$(jq -r '(.tag_last_pushed // .last_updated // empty)' "${body_file}" 2>/dev/null || true)
    pushed_epoch=$(jq -rn --arg t "${pushed}" \
        '$t | sub("\\.[0-9]+Z$"; "Z") | fromdateiso8601' 2>/dev/null || true)
    if ! [[ "${pushed_epoch}" =~ ^[0-9]+$ ]]; then
        echo "::error::${REPO}:${tag} (${branch}): could not read a push time from Docker Hub (got '${pushed}')"
        rows+=("| \`${branch}\` | \`${tag}\` | ? | could not read push time |")
        problems+=("\`${tag}\` (${branch}): could not read push time")
        continue
    fi

    # Compare in seconds so 50h30m is stale under a 50h limit; whole
    # hours are only for display.
    age_seconds=$((NOW_EPOCH - pushed_epoch))
    age_hours=$((age_seconds / 3600))
    if [[ "${age_seconds}" -gt "${max_age_seconds}" ]]; then
        echo "::error::${REPO}:${tag} (${branch}): last pushed ${pushed}, ${age_hours}h ago (limit ${MAX_AGE_HOURS}h)"
        rows+=("| \`${branch}\` | \`${tag}\` | ${pushed} | **stale: ${age_hours}h** |")
        problems+=("\`${tag}\` (${branch}): last pushed ${pushed}, ${age_hours}h ago")
    else
        echo "${REPO}:${tag} (${branch}): last pushed ${pushed}, ${age_hours}h ago"
        rows+=("| \`${branch}\` | \`${tag}\` | ${pushed} | ok (${age_hours}h) |")
    fi
done <<< "${TARGETS}"

if [[ "${checked}" -eq 0 ]]; then
    echo "::error::TARGETS contained no \"<branch> <tag>\" pairs"
    exit 1
fi

if [[ -n "${REPORT_FILE}" ]]; then
    {
        if [[ ${#problems[@]} -eq 0 ]]; then
            echo "All ${checked} \`${REPO}\` tags were pushed within ${MAX_AGE_HOURS}h."
        else
            echo "${#problems[@]} of ${checked} \`${REPO}\` tags are stale or could not be checked (limit ${MAX_AGE_HOURS}h):"
            echo ""
            for p in "${problems[@]}"; do
                echo "- ${p}"
            done
        fi
        echo ""
        echo "| Branch | Tag | Last pushed (UTC) | Status |"
        echo "| --- | --- | --- | --- |"
        for r in "${rows[@]}"; do
            echo "${r}"
        done
    } > "${REPORT_FILE}"
fi

if [[ ${#problems[@]} -gt 0 ]]; then
    echo "::error::${#problems[@]} of ${checked} tags are stale or could not be checked"
    exit 1
fi
echo "All ${checked} tags were pushed within ${MAX_AGE_HOURS}h."
