#!/usr/bin/env bash
#
# Copy images that were just published to Docker Hub onto a mirror
# registry (GitHub Container Registry by default), so CI and users have
# somewhere to pull from when Docker Hub refuses pulls
# (openemr/openemr#16430).
#
# Each ref is copied with `docker buildx imagetools create`, which
# writes the source's manifest list to the mirror without rebuilding,
# so both registries serve the same digests. Run it after the Docker
# Hub push, logged in to both registries.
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
#   MIRROR_REGISTRY  Optional. Registry the refs are copied to.
#                    Defaults to `ghcr.io`.
#   MIRROR_NAMESPACE Optional. Replaces each ref's namespace (the part
#                    before the first `/`) on the mirror, for
#                    registries that can't use `openemr`: ECR Public
#                    serves `openemr/openemr:8.2.0` as
#                    `public.ecr.aws/<alias>/openemr:8.2.0`. Defaults
#                    to keeping the namespace.
#
# Exit codes
#   0   Every non-dated ref was copied (or there was nothing to copy).
#   1   At least one copy failed. The script still tries every ref
#       before exiting, so one bad tag doesn't stop the rest.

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
    local mirror_registry="${MIRROR_REGISTRY:-ghcr.io}"
    local mirror_namespace="${MIRROR_NAMESPACE:-}"
    local ref target failures=0

    for ref in ${IMAGE_REFS//,/ }; do
        if [[ "${ref}" =~ ${DATED_TAG_PATTERN} ]]; then
            printf 'skip %s (dated tag)\n' "${ref}"
            continue
        fi
        target="${ref}"
        if [[ -n "${mirror_namespace}" ]]; then
            target="${mirror_namespace}/${ref#*/}"
        fi
        printf '==> %s/%s -> %s/%s\n' "${source_registry}" "${ref}" "${mirror_registry}" "${target}"
        if ! docker buildx imagetools create \
            -t "${mirror_registry}/${target}" "${source_registry}/${ref}"; then
            log_error "failed to mirror ${ref} to ${mirror_registry}"
            (( ++failures ))
        fi
    done

    if (( failures > 0 )); then
        return 1
    fi
}

main "$@"
