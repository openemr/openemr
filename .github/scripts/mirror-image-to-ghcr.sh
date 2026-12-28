#!/usr/bin/env bash
#
# Copy images that were just published to Docker Hub onto mirror
# registries (GitHub Container Registry by default), so CI and users have
# somewhere to pull from when Docker Hub refuses pulls
# (openemr/openemr#16430).
#
# Each ref is resolved to its Docker Hub digest once, and that digest is
# copied to every mirror with `docker buildx imagetools create`, which
# writes the manifest list without rebuilding. Every registry therefore
# serves the same digest under the tag, even if the Docker Hub tag moves
# while the copies run. Run it after the Docker Hub push, logged in to
# every registry.
#
# Only release and floating tags are mirrored. Dated tags
# (`<tag>-YYYY-MM-DD`) stay on Docker Hub: there are thousands of them,
# and the mirrors' free storage can't hold them all.
#
# Inputs (env)
#   IMAGE_REFS       Required. Docker Hub refs to mirror, separated by
#                    whitespace or commas (e.g.
#                    `openemr/openemr:8.2.0 openemr/openemr:latest`).
#   SOURCE_REGISTRY  Optional. Registry the refs are read from.
#                    Defaults to `docker.io`.
#   MIRRORS          Optional. Whitespace-separated destinations. A bare
#                    registry keeps the ref's namespace; `registry/ns`
#                    replaces it, as ECR Public needs
#                    (`public.ecr.aws/<alias>`). Defaults to `ghcr.io`.
#
# Exit codes
#   0   Every non-dated ref was copied (or there was nothing to copy).
#   1   At least one lookup or copy failed. The script still tries every
#       ref and mirror before exiting, so one failure doesn't stop the
#       rest.

set -euo pipefail

readonly DATED_TAG_PATTERN='-[0-9]{4}-[0-9]{2}-[0-9]{2}$'

log_error() {
    if [[ "${GITHUB_ACTIONS:-}" == 'true' ]]; then
        printf '::error::%s\n' "$1" >&2
    else
        printf 'error: %s\n' "$1" >&2
    fi
}

main() {
    : "${IMAGE_REFS:?IMAGE_REFS env var is required}"
    local source_registry="${SOURCE_REGISTRY:-docker.io}"
    local mirrors="${MIRRORS:-ghcr.io}"
    local ref manifest digest mirror target failures=0

    for ref in ${IMAGE_REFS//,/ }; do
        if [[ "${ref}" =~ ${DATED_TAG_PATTERN} ]]; then
            printf 'skip %s (dated tag)\n' "${ref}"
            continue
        fi
        # Pin the digest once, so a tag moving mid-run can't split mirrors.
        if ! manifest=$(docker buildx imagetools inspect --format '{{json .Manifest}}' "${source_registry}/${ref}") \
            || ! digest=$(jq -er .digest <<< "${manifest}"); then
            log_error "failed to resolve ${source_registry}/${ref}"
            (( ++failures ))
            continue
        fi
        for mirror in ${mirrors}; do
            if [[ "${mirror}" == */* ]]; then
                target="${mirror}/${ref#*/}"
            else
                target="${mirror}/${ref}"
            fi
            printf '==> %s/%s@%s -> %s\n' "${source_registry}" "${ref%:*}" "${digest}" "${target}"
            if ! docker buildx imagetools create \
                -t "${target}" "${source_registry}/${ref%:*}@${digest}"; then
                log_error "failed to mirror ${ref} to ${target}"
                (( ++failures ))
            fi
        done
    done

    if (( failures > 0 )); then
        return 1
    fi
}

main "$@"
