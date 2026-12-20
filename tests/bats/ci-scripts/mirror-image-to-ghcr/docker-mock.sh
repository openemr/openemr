#!/usr/bin/env bash
#
# Mock `docker` for BATS tests of mirror-image-to-ghcr.sh.
#
# Appends each invocation's arguments, one call per line, to
# $MOCK_DOCKER_LOG. Exits 1 when the joined arguments contain
# $MOCK_DOCKER_FAIL_MATCH (if set), so tests can fail a single call.
# `buildx imagetools inspect` prints a manifest whose digest is
# $MOCK_DIGEST (default `sha256:feed`).

set -euo pipefail

: "${MOCK_DOCKER_LOG:?MOCK_DOCKER_LOG must be set by helpers.bash}"

printf '%s\n' "$*" >> "${MOCK_DOCKER_LOG}"

if [[ -n "${MOCK_DOCKER_FAIL_MATCH:-}" && "$*" == *"${MOCK_DOCKER_FAIL_MATCH}"* ]]; then
    exit 1
fi

if [[ "$*" == 'buildx imagetools inspect '* ]]; then
    printf '{"mediaType":"application/vnd.oci.image.index.v1+json","digest":"%s"}\n' "${MOCK_DIGEST:-sha256:feed}"
fi
