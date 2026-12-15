#!/usr/bin/env bash
#
# Mock `curl` CLI for BATS tests of check-docker-tag-freshness.sh.
#
# Understands the invocation shape the script uses:
#
#   curl --connect-timeout 10 --max-time 30 -sS \
#       -o <response-body-file> -w '%{http_code}' <url>
#
# The URL ends in /tags/<tag>/. Per-tag fixtures live in
# ${MOCK_CURL_DIR}:
#
#   <tag>.code   HTTP status to print (default 200)
#   <tag>.body   bytes written to the -o file (default empty)
#   <tag>.exit   when present and nonzero, exit with this status before
#                writing anything (simulates DNS/TLS/timeout failure)
#
# Every call's URL is appended to ${MOCK_CURL_DIR}/calls.log.

set -euo pipefail

: "${MOCK_CURL_DIR:?MOCK_CURL_DIR must be set (helpers.bash exports it)}"

output_file=""
url=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        -o)
            output_file="$2"
            shift 2
            ;;
        -w|--connect-timeout|--max-time)
            shift 2
            ;;
        -*)
            shift
            ;;
        *)
            url="$1"
            shift
            ;;
    esac
done

echo "${url}" >> "${MOCK_CURL_DIR}/calls.log"
tag="${url%/}"
tag="${tag##*/}"

if [[ -f "${MOCK_CURL_DIR}/${tag}.exit" ]]; then
    exit_code=$(cat "${MOCK_CURL_DIR}/${tag}.exit")
    if [[ "${exit_code}" -ne 0 ]]; then
        exit "${exit_code}"
    fi
fi

http_code=200
if [[ -f "${MOCK_CURL_DIR}/${tag}.code" ]]; then
    http_code=$(cat "${MOCK_CURL_DIR}/${tag}.code")
fi
if [[ -n "${output_file}" ]]; then
    if [[ -f "${MOCK_CURL_DIR}/${tag}.body" ]]; then
        cat "${MOCK_CURL_DIR}/${tag}.body" > "${output_file}"
    else
        : > "${output_file}"
    fi
fi
printf '%s' "${http_code}"
