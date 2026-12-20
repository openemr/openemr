#!/usr/bin/env bash
#
# Point the runner's Docker daemon at a Docker Hub pull-through mirror.
#
# Called by with_registry_fallback in ci/ciLibrary.source only after pulls
# from Docker Hub have failed every retry, e.g. when Docker Hub locks out
# the runner's IP ("too many failed login attempts for username or IP
# address"). Fork PRs get no Docker Hub credentials and pull anonymously,
# so they hit that lockout first. Docker Hub stays the default; the mirror
# is only switched on for the rest of a job that has already failed to
# pull from it.
#
# mirror.gcr.io is Google's anonymous cache of Docker Hub. With
# registry-mirrors set, dockerd tries the mirror first and falls back to
# Docker Hub for anything the mirror lacks. Images in CI are pinned by
# digest, so a mirror cannot substitute different content.
#
# Restarting dockerd stops running containers, so call this before
# bringing a stack up, not while one is running.
#
# Inputs (env)
#   MIRROR_URL    optional, default "https://mirror.gcr.io".
#   DAEMON_JSON   optional, default "/etc/docker/daemon.json".
#   DOCKER_READY_TIMEOUT
#                 optional, default 60. Seconds to wait for dockerd to
#                 answer.
#
# Exit codes
#   0   mirror configured (or already present) and dockerd answering
#   1   not running in GitHub Actions, bad daemon.json, or dockerd did not
#       answer

set -euo pipefail

wait_for_docker() {
    local timeout="${DOCKER_READY_TIMEOUT:-60}"
    local waited=0
    until docker info > /dev/null 2>&1; do
        if (( waited >= timeout )); then
            echo "::error::dockerd did not answer within ${timeout}s."
            return 1
        fi
        sleep 1
        (( ++waited ))
    done
}

main() {
    local mirror_url="${MIRROR_URL:-https://mirror.gcr.io}"
    local daemon_json="${DAEMON_JSON:-/etc/docker/daemon.json}"

    # Rewriting daemon.json and restarting dockerd is for disposable CI
    # runners; never do it to a developer's machine.
    if [[ "${GITHUB_ACTIONS:-}" != 'true' ]]; then
        echo '::error::enable-docker-registry-mirror.sh only runs in GitHub Actions.'
        return 1
    fi

    local current='{}'
    if [[ -s "${daemon_json}" ]]; then
        current=$(< "${daemon_json}")
    fi

    local updated
    # --slurp reads the whole file, so a stream such as {}{} is rejected
    # instead of each document being rewritten; whitespace-only is {}.
    if ! updated=$(jq --slurp --arg mirror "${mirror_url}" '
        if length == 0 then
            {}
        elif length == 1 and (.[0] | type) == "object" then
            .[0]
        else
            error("expected one JSON object")
        end
        | if ((.["registry-mirrors"] // []) | index($mirror)) then
            empty
        else
            .["registry-mirrors"] = [$mirror] + (.["registry-mirrors"] // [])
        end
    ' <<< "${current}"); then
        echo "::error::${daemon_json} is not a single JSON object; not changing it."
        return 1
    fi

    if [[ -z "${updated}" ]]; then
        # A previous call may have written the mirror and then failed to
        # bring dockerd back, so confirm it answers before reporting success.
        echo "${mirror_url} is already a registry mirror; not restarting dockerd."
        wait_for_docker
        return 0
    fi

    echo "==> Adding ${mirror_url} to registry-mirrors in ${daemon_json}"
    sudo tee "${daemon_json}" > /dev/null <<< "${updated}"
    sudo systemctl restart docker
    wait_for_docker
    echo "==> dockerd restarted with ${mirror_url} as a registry mirror"
}

main "$@"
