#!/usr/bin/env bash
#
# Mock `docker` CLI for BATS tests of check-release-image-export-ignore.sh.
#
# Every call is appended to $MOCK_DOCKER_LOG. Supported subcommands:
#
#   docker image inspect <ref>   exit 0 unless MOCK_DOCKER_IMAGE_ABSENT=1
#   docker pull <ref>            exit 0 unless MOCK_DOCKER_PULL_FAILS=1
#   docker build ...             exit 0 (recorded only)
#   docker run --rm -i --entrypoint sh <ref> -c <script> sh <root> <mode>
#       Runs <script> with the host's sh, with <root> replaced by
#       $MOCK_IMAGE_ROOT, so the fixture directory stands in for the
#       image's web root and the script's own probe logic is exercised.

echo "$*" >> "${MOCK_DOCKER_LOG:?}"

case "$1" in
    image)
        [[ "${MOCK_DOCKER_IMAGE_ABSENT:-0}" == "1" ]] && exit 1
        exit 0
        ;;
    pull)
        [[ "${MOCK_DOCKER_PULL_FAILS:-0}" == "1" ]] && exit 1
        exit 0
        ;;
    build)
        exit 0
        ;;
    run)
        shift
        while [[ $# -gt 0 && "$1" != "-c" ]]; do shift; done
        [[ "$1" == "-c" ]] || { echo "mock docker: run without -c" >&2; exit 99; }
        script="$2"
        mode="$5"
        exec sh -c "${script}" sh "${MOCK_IMAGE_ROOT:?}" "${mode}"
        ;;
    *)
        echo "mock docker: unsupported subcommand $1" >&2
        exit 99
        ;;
esac
