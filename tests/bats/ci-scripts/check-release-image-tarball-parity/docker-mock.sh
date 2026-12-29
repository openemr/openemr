#!/usr/bin/env bash
#
# Mock `docker` CLI for BATS tests of check-release-image-tarball-parity.sh.
#
# Every call is appended to $MOCK_DOCKER_LOG. Supported subcommand:
#
#   docker run --rm -i --entrypoint sh <ref> -c <script> sh <root>
#       Runs <script> with the host's sh against $MOCK_IMAGE_ROOT instead
#       of <root>, so a fixture directory stands in for the image's web
#       root and the script's own listing runs unchanged. Exits 1 when
#       MOCK_DOCKER_RUN_FAILS=1.

echo "$*" >> "${MOCK_DOCKER_LOG:?}"

case "$1" in
    run)
        [[ "${MOCK_DOCKER_RUN_FAILS:-0}" == "1" ]] && exit 1
        shift
        while [[ $# -gt 0 && "$1" != "-c" ]]; do shift; done
        [[ "$1" == "-c" ]] || { echo "mock docker: run without -c" >&2; exit 99; }
        exec sh -c "$2" sh "${MOCK_IMAGE_ROOT:?}"
        ;;
    *)
        echo "mock docker: unsupported subcommand $1" >&2
        exit 99
        ;;
esac
