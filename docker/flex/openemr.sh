#!/usr/bin/env bash
# ============================================================================
# OpenEMR Flex Container Startup Script
# ============================================================================
# This script runs when the flex container starts and handles all setup tasks
# needed to get OpenEMR running. Unlike versioned containers, the flex container
# fetches OpenEMR source code at runtime from a configurable git repository,
# making it suitable for testing different branches, tags, or forks.
#
# Key Features:
#   - Runtime OpenEMR source fetching (configurable via FLEX_REPOSITORY env vars)
#   - Runtime dependency building (composer/npm can run at container startup)
#   - Support for multiple development modes (EASY_DEV_MODE, EASY_DEV_MODE_NEW, etc.)
#   - Automated database setup and configuration
#   - Multi-container coordination (swarm mode)
#   - SSL/TLS certificate management
#   - Redis session configuration
#   - File permissions management
#
# Environment Variables:
#   Required for flex mode:
#     - FLEX_REPOSITORY: Git repository URL (default: https://github.com/openemr/openemr.git)
#     - FLEX_REPOSITORY_BRANCH or FLEX_REPOSITORY_TAG: Branch or tag to use
#   Required for auto installation:
#     - MYSQL_HOST: Database server hostname
#     - MYSQL_ROOT_PASS: Database root password (use 'BLANK' for empty password)
#   Optional:
#     - MYSQL_USER, MYSQL_PASS, MYSQL_DATABASE: Database credentials
#     - OE_USER, OE_PASS: OpenEMR admin credentials
#     - EASY_DEV_MODE: 'yes' to skip permission changes (for volume mounts)
#     - EASY_DEV_MODE_NEW: 'yes' to use local repo instead of downloading
#     - INSANE_DEV_MODE: 'yes' for devtools support
#     - FORCE_NO_BUILD_MODE: 'yes' to skip composer/npm builds
#     - DEVELOPER_TOOLS: 'yes' to install development tools
#     - GITHUB_COMPOSER_TOKEN: GitHub token for composer
#     - REDIS_SERVER: Redis server address
#     - PCOV_ON: Enable PCOV for code coverage (mutually exclusive with XDebug)
#     - XDEBUG_ON: Enable XDebug for debugging
#
# Usage:
#   Called automatically by Docker CMD, but can be run manually for testing
# ============================================================================

set -euo pipefail

# ============================================================================
# OPTIONAL STARTUP PHASE TIMING
# ============================================================================
# When OPENEMR_FLEX_TIMING=1, emit "TIMING:" markers at each long-running
# startup phase. Enabled in the flex test workflows so any future startup
# slowdown can be localized to a specific phase (openemr-devops#797).
# Silent when the env var is unset or anything other than "1".
flex_timing() {
    [[ "${OPENEMR_FLEX_TIMING:-}" = "1" ]] || return 0
    local now
    now=$(date +%s)
    # Write to stderr: bash's stdout is fully-buffered when piped to docker,
    # so small printf lines stay in the userspace buffer and get lost when
    # the container is SIGKILLed at the healthcheck timeout. Stderr is
    # line-buffered (or unbuffered) per C99, so the \n flushes immediately.
    printf 'TIMING: %s %s\n' "${now}" "$1" >&2
}

# GitHub zipball 504s are common when Composer pulls many dist files in
# parallel. Retry both per-file (COMPOSER_MAX_RETRIES) and the whole
# install so a burst of 504s does not fail container startup. Successful
# downloads stay in the Composer cache, so later attempts are cheap.
composer_install_with_retry() {
    local attempt=1
    local max_attempts=5
    export COMPOSER_MAX_RETRIES="${COMPOSER_MAX_RETRIES:-8}"
    until composer install "$@"; do
        if (( attempt >= max_attempts )); then
            printf 'ERROR: composer install failed after %s attempts\n' "${attempt}" >&2
            return 1
        fi
        printf 'WARNING: composer install failed (attempt %s/%s), retrying in 15s...\n' \
            "${attempt}" "${max_attempts}" >&2
        (( ++attempt ))
        sleep 15
    done
}

# ============================================================================
# SHELL LIBRARY SOURCING
# ============================================================================
# Load helper functions from devtoolsLibrary.source
# This provides utility functions for database operations, configuration, etc.
# shellcheck source=SCRIPTDIR/utilities/devtoolsLibrary.source
. /root/devtoolsLibrary.source

# ============================================================================
# HOST UID/GID PASSTHROUGH
# ============================================================================
# When the host bind-mounts the webroot (e.g., docker/development-easy
# stacks where the openemr source lives on the host filesystem), allow
# the host to specify its uid/gid via HOST_UID/HOST_GID env vars so
# the in-container apache user adopts them. Without this, apache stays
# at uid=1000 (Alpine default, set in the Dockerfile) and any host
# whose uid is not 1000 (CI runners, multi-user dev boxes, distros that
# start uids at 1001, macOS via Docker Desktop) gets bind-mount files
# apache writes that they can't modify on the host — `git commit`
# fails with EACCES, IDE writes get rejected, etc.
#
# This runs BEFORE any chown operations in the entrypoint so subsequent
# `chown apache:apache` calls target the adopted uid. The chown of the
# webroot bind mount (auto_setup) and per-file caches then naturally
# match the host's ownership.
#
# Backwards compatible: if HOST_UID is unset or empty, no change —
# apache stays at its Dockerfile-baked uid=1000. Idempotent: re-running
# with the same HOST_UID is a no-op against the same apache identity.
# Silently no-op on HOST_UID=0 (root) — apache should never run as root.
#
# Non-numeric values (e.g., HOST_UID=foo from a compose-env typo) log a
# warning to stderr and fall back to the default rather than aborting
# startup under set -euo pipefail.
#
# Limitation: changing HOST_UID between container starts against the
# same set of named volumes leaves old-uid-owned files inside those
# volumes that the new apache uid can't write. Recover with
# `docker compose down -v` (purges volumes) then bring up fresh.
if [[ -z "${HOST_UID:-}" ]] || [[ "${HOST_UID}" = "0" ]]; then
    : # unset or root — no-op
elif ! [[ "${HOST_UID}" =~ ^[0-9]+$ ]]; then
    echo "Warning: HOST_UID='${HOST_UID}' is not numeric; ignoring (apache stays at uid=1000)" >&2
else
    # GID is optional; validate it independently so a bad HOST_GID
    # doesn't block a good HOST_UID adoption.
    if [[ -n "${HOST_GID:-}" ]] && [[ "${HOST_GID}" != "0" ]]; then
        if [[ "${HOST_GID}" =~ ^[0-9]+$ ]]; then
            # -o (non-unique) tolerates a collision with an existing
            # group (e.g. on some hosts uid/gid 1000 maps to a system
            # group); the override is intentional.
            groupmod -o -g "${HOST_GID}" apache
        else
            echo "Warning: HOST_GID='${HOST_GID}' is not numeric; ignoring gid override" >&2
        fi
    fi
    echo "Adopting host uid/gid: HOST_UID=${HOST_UID} HOST_GID=${HOST_GID:-(unset)}"
    # -o (non-unique) for the same reason as groupmod above.
    usermod -o -u "${HOST_UID}" apache
fi

# ============================================================================
# PATH CONFIGURATION
# ============================================================================
# Define paths used throughout the script for OpenEMR installation and configuration
OE_ROOT="/var/www/localhost/htdocs/openemr"
# shellcheck disable=SC2034  # AUTO_CONFIG is defined for consistency with 7.0.5, may be used in future
AUTO_CONFIG="/var/www/localhost/htdocs/openemr/auto_configure.php"
SQLCONF_FILE="${OE_ROOT}/sites/default/sqlconf.php"

# ============================================================================
# DATABASE CONFIGURATION
# ============================================================================
# OpenEMR requires a MySQL/MariaDB database. These variables control the
# database connection and credentials. Defaults are provided for development.
MYSQL_HOST="${MYSQL_HOST:-mysql}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
MYSQL_ROOT_USER="${MYSQL_ROOT_USER:-root}"
MYSQL_ROOT_PASS="${MYSQL_ROOT_PASS:-root}"
MYSQL_USER="${MYSQL_USER:-openemr}"
MYSQL_PASS="${MYSQL_PASS:-openemr}"
MYSQL_DATABASE="${MYSQL_DATABASE:-openemr}"
MYSQL_COLLATION="${MYSQL_COLLATION:-utf8mb4_general_ci}"

# ============================================================================
# OPENEMR ADMIN USER CONFIGURATION
# ============================================================================
# Initial administrator account created during first-time setup.
# IMPORTANT: Change these defaults in production!
OE_USER="${OE_USER:-admin}"
OE_USER_NAME="${OE_USER_NAME:-Administrator}"
OE_PASS="${OE_PASS:-pass}"

# ============================================================================
# OPERATION MODE SETTINGS
# ============================================================================
# Control container behavior for different deployment scenarios
MANUAL_SETUP="${MANUAL_SETUP:-no}"
K8S="${K8S:-}"
SWARM_MODE="${SWARM_MODE:-no}"

# defaults
: "${DEMO_MODE:=no}" \
  "${DEVELOPER_TOOLS:=no}" \
  "${EASY_DEV_MODE:=no}" \
  "${EASY_DEV_MODE_NEW:=no}" \
  "${EMPTY:=no}" \
  "${FLEX_REPOSITORY_TAG:=}" \
  "${FORCE_NO_BUILD_MODE:=no}" \
  "${GITHUB_COMPOSER_TOKEN:=}" \
  "${GITHUB_COMPOSER_TOKEN_ENCODED:=}" \
  "${GITHUB_COMPOSER_TOKEN_ENCODED_ALTERNATE:=}" \
  "${INSANE_DEV_MODE:=no}" \
  "${K8S:=}" \
  "${MANUAL_SETUP:=no}" \
  "${PCOV_ON:=no}" \
  "${REDIS_PASSWORD:=}" \
  "${REDIS_SERVER:=}" \
  "${REDIS_USERNAME:=}" \
  "${SWARM_MODE:=no}" \
  "${XDEBUG_IDE_KEY:=}" \
  "${XDEBUG_ON:=no}"

# Normalize PCOV_ON to "true" or "false" for simpler checks
case "${PCOV_ON,,}" in
    1|yes|true) PCOV_ON=true ;;
    *) PCOV_ON=false ;;
esac

# Disable git's CVE-2022-24765 ownership check for the bind-mounted
# OpenEMR working tree. When the host UID does not match the container's
# apache UID (common on macOS Docker Desktop, WSL2, GitHub Codespaces),
# git refuses to operate without this. Without it, in-container git
# tooling fails: npm postinstall hooks (husky, lint-staged), prek,
# composer scripts that read commit metadata, and openemr-cmd commands
# that shell out to git.
#
# Runs unconditionally on every container start, before any code path
# that might invoke git. Scoped to DEVELOPER_TOOLS=yes only: production
# images COPY the source rather than bind-mount it, so .git is owned by
# the container's build user and the ownership check passes naturally.
#
# --replace-all (vs --add) so /etc/gitconfig stays stable across restarts;
# specific path (vs '*') keeps the ownership check intact for any other
# repos that might exist in the container.
if [[ "${DEVELOPER_TOOLS}" = "yes" ]]; then
    git config --system --replace-all safe.directory /var/www/localhost/htdocs/openemr
fi

# Install development-only Alpine packages that openemr-cmd subcommands and
# the e2e test runner depend on:
#   chromium / chromium-chromedriver  for Symfony Panther (e2e tests)
#   py3-codespell                     for openemr-cmd cps / cq (codespell)
#   pre-commit                        for openemr-cmd prek -- the in-container
#                                     tool is Python's 'pre-commit'; openemr-cmd
#                                     exposes it under the label 'prek' so the
#                                     host-side and docker-side CLIs share a name
#   actionlint                        for the actionlint-system pre-commit hook;
#                                     openemr-cmd prek substitutes actionlint-docker
#                                     -> actionlint-system at invocation time
#                                     because DinD is not available from inside
#                                     this container
#   php${PHP_VERSION_ABBR}-pdo_sqlite for in-process SQLite via Doctrine DBAL.
#                                     HolidayServiceTest in the isolated test
#                                     suite builds an in-memory ':memory:'
#                                     SQLite connection in setUp; without
#                                     pdo_sqlite the whole class fatals with
#                                     'could not find driver' at driver init.
#
# Runs at top of script (not inside NEED_COMPOSER_BUILD) because apk packages
# live in the container's writable rootfs, not in any named volume. A
# 'docker compose down --keep-volumes && up' recreates the rootfs but
# preserves vendor (NEED_COMPOSER_BUILD=false), which would otherwise leave
# these binaries missing in the new container.
#
# Idempotent: 'apk info -e' guards short-circuit when everything is already
# installed. Tolerant of network failures.
if [[ "${DEVELOPER_TOOLS}" = "yes" ]] && {
       ! apk info -e chromium                                   >/dev/null 2>&1 || \
       ! apk info -e chromium-chromedriver                      >/dev/null 2>&1 || \
       ! apk info -e py3-codespell                              >/dev/null 2>&1 || \
       ! apk info -e pre-commit                                 >/dev/null 2>&1 || \
       ! apk info -e actionlint                                 >/dev/null 2>&1 || \
       ! apk info -e "php${PHP_VERSION_ABBR?}-pdo_sqlite"        >/dev/null 2>&1; }; then
    apk add --no-cache chromium chromium-chromedriver py3-codespell pre-commit actionlint \
        "php${PHP_VERSION_ABBR?}-pdo_sqlite" \
        || echo "dev apk packages: install failed; some openemr-cmd subcommands may be unavailable" >&2
fi

auto_setup() {
    prepareVariables

    # Update heartbeat before starting setup (if in swarm mode)
    [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat

    # Only set permissions if not in EASY_DEV_MODE (optimized: use -exec {} + instead of \; for better performance)
    if [[ "${EASY_DEV_MODE}" != "yes" ]]; then
        # Use {} + instead of {} \; to batch file operations and reduce process overhead
        find /var/www/localhost/htdocs/openemr -type f -not -perm 600 -exec chmod 600 {} + 2>/dev/null || true
    fi

    # Create temporary file cache directory for auto_configure.php to use
    # This enables opcache file caching for faster PHP execution during installation
    TMP_FILE_CACHE_LOCATION="/tmp/php-file-cache"
    mkdir -p "${TMP_FILE_CACHE_LOCATION}"
    # Apache is the only writer (we drop to apache below via su -p);
    # chown and restrict the dir to that user. The dir is rm -rf'd at
    # the end of this entrypoint either way.
    chown apache:apache "${TMP_FILE_CACHE_LOCATION}"
    chmod 0700 "${TMP_FILE_CACHE_LOCATION}"

    # Create auto_configure.ini to leverage opcache for faster installation
    {
        echo "opcache.enable=1"
        echo "opcache.enable_cli=1"
        echo "opcache.file_cache=${TMP_FILE_CACHE_LOCATION}"
        echo "opcache.file_cache_only=1"
        echo "opcache.file_cache_consistency_checks=1"
        echo "opcache.enable_file_override=1"
        echo "opcache.max_accelerated_files=1000000"
    } > auto_configure.ini

    # Update heartbeat right before long-running PHP command
    [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat

    # Scoped heartbeat around the one opaque PHP call that can exceed
    # LEADER_TIMEOUT (300s). Bounded to 15 iterations (~15 min) so a
    # genuinely hung install eventually releases the lease and lets a
    # follower take over. Step-boundary heartbeat semantics are preserved
    # everywhere else — this is the single phase we can't subdivide.
    local auto_config_heartbeat_pid=
    if [[ "${AUTHORITY}" = "yes" ]]; then
        (
            for _ in $(seq 1 15); do
                sleep 60
                update_leader_heartbeat
            done
        ) &
        auto_config_heartbeat_pid=$!
    fi

    # Run auto_configure with optimized PHP settings.
    # Drop privileges to apache: auto_configure.php goes through the
    # Installer class, which openemr#12267's RootCliGuard refuses to
    # run as root. `su-exec` exec's the program directly with no
    # intervening shell, preserving env and passing each arg
    # verbatim — see run_php_as_apache in devtoolsLibrary.source for
    # the rationale on using su-exec instead of busybox su.
    # The Dockerfile sets auto_configure.php to mode 000 as a safety
    # measure (root can read regardless); briefly chmod to 0644 so
    # apache can read it. The file is rm'd at the end of this
    # entrypoint either way.
    chmod 0644 /var/www/localhost/htdocs/auto_configure.php
    local auto_config_rc=0
    su-exec apache \
        php /var/www/localhost/htdocs/auto_configure.php -c auto_configure.ini -f "${CONFIGURATION}" || auto_config_rc=$?

    # Reap the scoped heartbeat regardless of php exit status.
    if [[ -n "${auto_config_heartbeat_pid}" ]]; then
        kill "${auto_config_heartbeat_pid}" 2>/dev/null || true
        wait "${auto_config_heartbeat_pid}" 2>/dev/null || true
    fi

    if (( auto_config_rc != 0 )); then
        return 1
    fi

    # Update heartbeat after PHP execution completes
    [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat

    # Remove temporary file cache directory and auto_configure.ini
    rm -rf "${TMP_FILE_CACHE_LOCATION}"
    rm -f auto_configure.ini

    echo "OpenEMR configured."
    CONFIG=$(php -r "require_once('/var/www/localhost/htdocs/openemr/sites/default/sqlconf.php'); echo \$config;")
    if [[ "${CONFIG}" = "0" ]]; then
        echo "Error in auto-config. Configuration failed."
        exit 2
    fi

    # Update heartbeat after configuration verification
    [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat

    if [[ "${DEMO_MODE}" = "standard" ]]; then
        demoData
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
    fi

    if [[ "${SQL_DATA_DRIVE}" != "" ]]; then
        sqlDataDrive
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
    fi

    setGlobalSettings
    # Final heartbeat update after setup completion
    [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
}

# ============================================================================
# DATABASE WAITING FUNCTIONS
# ============================================================================

# Waits for MySQL/MariaDB to be ready to accept connections.
# This is critical because the database container may start simultaneously
# with this container, and databases need time to initialize.
#
# Uses mysqladmin ping for efficient health checking and implements
# exponential backoff to reduce unnecessary connection attempts.
wait_for_mysql() {
    local -i retries=60
    local -i initial_delay=1
    local -i max_delay=5
    local -i current_delay=${initial_delay}
    echo "Waiting for MySQL at ${MYSQL_HOST}:${MYSQL_PORT}..."

    # Try immediate connection first (MySQL might already be ready)
    # Honor the same mysql-ca convention as DatabaseConnectionOptions::inferSslPaths():
    # if the site provides a CA bundle at sites/default/documents/certificates/mysql-ca,
    # verify the server against it. The MariaDB 11.4+ client verifies certificates by
    # default and otherwise rejects servers whose CA is not in the system trust store
    # (e.g. Amazon RDS), which breaks these readiness checks.
    MYSQL_CA_FILE="/var/www/localhost/htdocs/openemr/sites/default/documents/certificates/mysql-ca"
    MYSQL_SSL_OPTS=()
    if [[ -f "${MYSQL_CA_FILE}" ]]; then
        MYSQL_SSL_OPTS=(--ssl-ca="${MYSQL_CA_FILE}")
    fi

    # Use mysqladmin ping for more efficient health check
    if mysqladmin ping \
        --host="${MYSQL_HOST}" \
        --port="${MYSQL_PORT}" \
        --user="${MYSQL_ROOT_USER}" \
        --password="${MYSQL_ROOT_PASS}" \
        "${MYSQL_SSL_OPTS[@]}" \
        --silent >/dev/null 2>&1; then
        echo "MySQL is ready!"
        return 0
    fi

    while (( retries-- > 0 )); do
        # Test database connectivity using mysqladmin ping
        if mysqladmin ping \
            --host="${MYSQL_HOST}" \
            --port="${MYSQL_PORT}" \
            --user="${MYSQL_ROOT_USER}" \
            --password="${MYSQL_ROOT_PASS}" \
            "${MYSQL_SSL_OPTS[@]}" \
            --silent >/dev/null 2>&1; then
            echo "MySQL is ready!"
            return 0
        fi

        # Exponential backoff: start with shorter delays, increase gradually
        # Only print message every 5 retries to reduce log noise
        if (( retries % 5 == 0 || current_delay <= 2 )); then
            echo "MySQL not ready yet, retrying in ${current_delay} seconds... (${retries} attempts remaining)"
        fi
        sleep "${current_delay}"

        # Increase delay gradually (exponential backoff), but cap at max_delay
        if (( ++current_delay > max_delay )); then
            current_delay=${max_delay}
        fi
    done

    echo "ERROR: Timed out waiting for MySQL at ${MYSQL_HOST}:${MYSQL_PORT}" >&2
    return 1
}

# Waits for Redis to be available (if Redis is configured).
# Redis is optional but recommended for session storage and horizontal scaling.
wait_for_redis() {
    # Skip if Redis isn't configured
    [[ -z "${REDIS_SERVER:-}" ]] && return 0

    # Parse Redis server address (format: "host:port" or just "host")
    local redis_host
    local redis_port
    IFS=: read -r redis_host redis_port _ <<< "${REDIS_SERVER}"
    redis_port="${redis_port:-6379}"  # Default Redis port

    # Try to connect to Redis using netcat (allow time for DNS and service startup)
    local -i retries=30
    while (( retries-- > 0 )); do
        if command -v nc >/dev/null 2>&1 && nc -z "${redis_host}" "${redis_port}" >/dev/null 2>&1; then
            echo "Redis is ready!"
            return 0
        fi
        sleep 1
    done

    echo "ERROR: Redis at ${REDIS_SERVER} not reachable after 30 retries" >&2
    return 1
}

# Checks if OpenEMR has already been configured.
# Returns "1" if configured, "0" if not configured yet.
is_configured() {
    php -r "if (is_file('${SQLCONF_FILE}')) { require '${SQLCONF_FILE}'; echo isset(\$config) && \$config ? 1 : 0; } else { echo 0; }" 2>/dev/null | tail -1 || echo 0
}

# ============================================================================
# CONTAINER ROLE DEFINITIONS
# ============================================================================
# AUTHORITY: Right to change OpenEMR's configured state
#   - true for singletons, swarm leaders, and Kubernetes startup jobs
#   - false for swarm members and Kubernetes workers
#
# OPERATOR: Right to launch Apache and serve OpenEMR
#   - true for singletons, swarm members (leader or otherwise), and Kubernetes workers
#   - false for Kubernetes startup jobs and manual image runs

AUTHORITY=yes
OPERATOR=yes
SWARM_WAIT_DEFERRED=no

# Kubernetes-specific role assignment
if [[ "${K8S}" = "admin" ]]; then
    OPERATOR=no
elif [[ "${K8S}" = "worker" ]]; then
    AUTHORITY=no
fi

# ============================================================================
# SWARM MODE COORDINATION FUNCTIONS
# ============================================================================
# When running multiple containers (swarm mode), coordinate to ensure only
# one container performs the initial setup to avoid conflicts.

# Returns whether we should wait for the leader to finish setup.
# Returns 0 (wait) if setup is not complete, 1 (don't wait) if complete.
# Setup is complete if the file exists.
swarm_wait() {
    [[ ! -f "${OE_ROOT}/sites/docker-completed" ]]
}

# Leader lease files. The first claim is sites/docker-leader; each takeover
# from a stale leader claims the next generation (docker-leader.1,
# docker-leader.2, ...). Every claim is an exclusive create (noclobber, i.e.
# O_CREAT|O_EXCL, which a shared NFS volume decides on the server), so exactly
# one container wins each generation, and no container ever deletes a lease.
# Deleting the stale lease and then creating a new one, as this used to do,
# let a slower follower delete the lease a faster follower had just created
# and become a second leader.

# Prints the path of the newest leader lease file, or nothing if none exists.
current_leader_file() {
    local base="${OE_ROOT}/sites/docker-leader"
    [[ -f "${base}" ]] || return 0
    local current="${base}"
    local -i gen=1
    while [[ -f "${base}.${gen}" ]]; do
        current="${base}.${gen}"
        gen+=1
    done
    echo "${current}"
}

# Prints the lease file that the next claim must create, given the newest one
# (empty when there is no lease yet).
next_leader_file() {
    local current="$1"
    local base="${OE_ROOT}/sites/docker-leader"
    if [[ -z "${current}" ]]; then
        echo "${base}"
    elif [[ "${current}" = "${base}" ]]; then
        echo "${base}.1"
    else
        echo "${base}.$(( ${current##*.} + 1 ))"
    fi
}

# Returns 0 if the given lease file has not been refreshed within the leader
# timeout (default 5 minutes), meaning its leader crashed or froze.
is_lease_stale() {
    local lease_file="$1"
    local -i leader_timeout="${LEADER_TIMEOUT:-300}"
    local -i now
    now=$(date +%s)
    local -i lease_mtime
    lease_mtime=$(stat -c %Y "${lease_file}" 2>/dev/null || stat -f %m "${lease_file}" 2>/dev/null || echo 0)
    (( now - lease_mtime > leader_timeout ))
}

# Checks if the current leader container has stopped responding (become stale).
# No lease at all also counts: nobody is leading.
is_leader_stale() {
    local lease_file
    lease_file=$(current_leader_file)
    [[ -z "${lease_file}" ]] && return 0
    # shellcheck disable=SC2310  # set -e behavior in conditionals is intentional
    is_lease_stale "${lease_file}"
}

# Tries to become the leader container. Claims the first lease if there is
# none, or the next generation if the newest lease is stale; otherwise this
# container is a follower.
try_become_leader() {
    # If setup is already complete, nobody needs to be leader
    if [[ -f "${OE_ROOT}/sites/docker-completed" ]]; then
        AUTHORITY=no
        echo "Setup already complete, this instance is a follower (AUTHORITY=no)"
        return 0
    fi

    local current target
    current=$(current_leader_file)
    if [[ -n "${current}" ]]; then
        # shellcheck disable=SC2310  # set -e behavior in conditionals is intentional
        if ! is_lease_stale "${current}"; then
            AUTHORITY=no
            echo "This instance is a follower (AUTHORITY=no)"
            return 0
        fi
        echo "Current leader appears stale, attempting to take over..."
    fi
    target=$(next_leader_file "${current}")

    # Claim the lease atomically; losing the race means another container won.
    set -o noclobber
    if { date +%s > "${target}"; } 2>/dev/null; then
        AUTHORITY=yes
        LEADER_FILE="${target}"
        echo "This instance is the docker-leader (AUTHORITY=yes)"
    else
        AUTHORITY=no
        echo "This instance is a follower (AUTHORITY=no)"
    fi
    set +o noclobber
    return 0
}

# Updates this leader's lease file with the current timestamp (heartbeat).
# This lets followers know the leader is still alive and working.
update_leader_heartbeat() {
    if [[ "${AUTHORITY}" = "yes" && -n "${LEADER_FILE:-}" ]]; then
        date +%s > "${LEADER_FILE}" 2>/dev/null || true
    fi
}

# Waits for the swarm leader to finish setup before reading shared configuration.
wait_for_swarm_completion() {
    if [[ "${AUTHORITY}" = "no" && ! -f "${OE_ROOT}/sites/docker-completed" ]]; then
        echo "Waiting for docker-leader to finish configuration (with timeout-based recovery)..."
        local -i max_wait_time="${LEADER_WAIT_TIMEOUT:-600}"  # Default: 10 minutes
        local -i waited=0

        # Wait for setup completion with stale leader detection
        # shellcheck disable=SC2310  # set -e behavior in conditionals is intentional
        while swarm_wait && (( waited < max_wait_time )); do
            # Check if leader has died
            # shellcheck disable=SC2310  # set -e behavior in conditionals is intentional
            if is_leader_stale; then
                echo "Leader appears to have crashed, attempting to take over..."
                try_become_leader
                if [[ "${AUTHORITY}" = "yes" ]]; then
                    echo "Successfully became leader after previous leader failure"
                    break
                fi
            fi
            sleep 10
            (( waited += 10 ))
        done

        # Try one more time to become leader (in case leader died just as we
        # timed out). Guard on AUTHORITY=no: if we already took over inside the
        # wait loop above (break'd out with AUTHORITY=yes), we hold the newest
        # lease, so calling try_become_leader again would see that fresh lease
        # and demote us back to a follower.
        if [[ "${AUTHORITY}" = "no" ]] && [[ ! -f "${OE_ROOT}/sites/docker-completed" ]]; then
            try_become_leader
            if [[ "${AUTHORITY}" = "yes" ]]; then
                echo "Promoted to leader after waiting period"
            fi
        fi

        # If we timed out, check if configuration actually exists
        if [[ ! -f "${OE_ROOT}/sites/docker-completed" ]]; then
            local config_state
            config_state=$(is_configured)
            if [[ "${config_state}" = "1" ]]; then
                # Configuration exists, create completion marker
                touch "${OE_ROOT}/sites/docker-completed" 2>/dev/null || true
                echo "Configuration detected, marking swarm as completed"
            fi
        fi
    fi
}

# If we're the leader, create initiation marker and restore swarm pieces.
prepare_swarm_leader() {
    if [[ "${AUTHORITY}" = "yes" ]]; then
        touch "${OE_ROOT}/sites/docker-initiated"
        update_leader_heartbeat

        # Restore swarm-pieces if needed (for swarm mode with empty volumes)
        if [[ ! -f /etc/ssl/openssl.cnf ]]; then
            echo "Restoring empty /etc/ssl directory..."
            rsync --owner --group --perms --recursive --links /swarm-pieces/ssl /etc/
        fi
        if [[ ! -d "${OE_ROOT}/sites/default" ]]; then
            echo "Restoring empty ${OE_ROOT}/sites directory..."
            rsync --owner --group --perms --recursive --links /swarm-pieces/sites "${OE_ROOT}/"
        fi
    fi
}

# Handles swarm mode coordination: leader election and follower waiting.
handle_swarm_mode() {
    # Skip coordination if swarm mode isn't enabled
    if [[ "${SWARM_MODE}" != "yes" ]]; then
        return 0
    fi

    # Try to become the leader
    try_become_leader

    # Flex followers can prepare local source/dependencies while the leader
    # configures the shared sites volume, then wait before reading sqlconf.php.
    if [[ "${AUTHORITY}" = "no" && ! -f "${OE_ROOT}/sites/docker-completed" ]]; then
        SWARM_WAIT_DEFERRED=yes
        echo "Deferring docker-leader wait until local flex build is ready"
        return 0
    fi

    wait_for_swarm_completion
    prepare_swarm_leader
}

# ============================================================================
# SWARM MODE COORDINATION (MAIN EXECUTION)
# ============================================================================
handle_swarm_mode
[[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat

# ============================================================================
# SSL/TLS CERTIFICATE CONFIGURATION
# ============================================================================
# Configure SSL/TLS certificates. In swarm mode, followers may generate
# their own self-signed certs if /etc/ssl is not shared.
# Leaders always generate certs; followers only if certs don't exist
if [[ "${AUTHORITY}" = "yes" || ! -f /etc/ssl/certs/webserver.cert.pem || ! -f /etc/ssl/private/webserver.key.pem ]]; then
    sh ssl.sh &
    SSL_PID=$!
fi

# ============================================================================
# FLEX CONTAINER: RUNTIME SOURCE CODE FETCHING
# ============================================================================
# The flex container fetches OpenEMR source code from git at runtime.
# This allows testing different branches, tags, or forks without rebuilding
# the Docker image. The source is cloned to /var/www/localhost/htdocs/openemr
# before any dependency building or configuration occurs.
if [[ -f /var/www/localhost/htdocs/auto_configure.php ]] && [[ "${EMPTY}" != "yes" ]] &&
   [[ "${EASY_DEV_MODE_NEW}" != "yes" ]]; then
    echo "Configuring a new flex openemr docker"
    if [[ "${FLEX_REPOSITORY:-}" = "" ]]; then
        echo "Missing FLEX_REPOSITORY environment setting, so using https://github.com/openemr/openemr.git"
        FLEX_REPOSITORY="https://github.com/openemr/openemr.git"
    fi
    if [[ "${FLEX_REPOSITORY_BRANCH:-}" = "" ]] &&
       [[ "${FLEX_REPOSITORY_TAG:-}" = "" ]]; then
        echo "Missing FLEX_REPOSITORY_BRANCH or FLEX_REPOSITORY_TAG environment setting, so using FLEX_REPOSITORY_BRANCH setting of master"
        FLEX_REPOSITORY_BRANCH="master"
    fi

    cd /

    if [[ "${FLEX_REPOSITORY_BRANCH}" != "" ]]; then
        echo "Collecting ${FLEX_REPOSITORY_BRANCH} branch from ${FLEX_REPOSITORY} repository"
        git clone "${FLEX_REPOSITORY}" --branch "${FLEX_REPOSITORY_BRANCH}" --depth 1
    else
        echo "Collecting ${FLEX_REPOSITORY_TAG} tag from ${FLEX_REPOSITORY} repository"
        git clone "${FLEX_REPOSITORY}"
        cd openemr
        git checkout "${FLEX_REPOSITORY_TAG}"
        cd ../
    fi
    if [[ "${AUTHORITY}" = "yes" ]] &&
       [[ "${SWARM_MODE}" = "yes" ]]; then
        touch openemr/sites/default/docker-initiated
    fi
    if [[ "${AUTHORITY}" = "no" ]] &&
       [[ "${SWARM_MODE}" = "yes" ]]; then
        # non-leader is building so remove the openemr/sites directory to avoid breaking anything in leader's build
        rm -fr openemr/sites
    fi
    rsync --ignore-existing --recursive --links --exclude .git openemr /var/www/localhost/htdocs/
    rm -fr openemr
    cd /var/www/localhost/htdocs/
fi

# ============================================================================
# EASY DEV MODE: USE LOCAL REPOSITORY
# ============================================================================
# When EASY_DEV_MODE_NEW is enabled, use a local repository mounted at /openemr
# instead of fetching from git. This is useful for development where the code
# is already available in a volume mount.
if [[ "${EASY_DEV_MODE_NEW}" = "yes" ]]; then
    echo "EASY_DEV_MODE_NEW enabled: Using local repository from /openemr"
    rsync --ignore-existing --recursive --links --exclude .git /openemr /var/www/localhost/htdocs/
fi

# ============================================================================
# RUNTIME DEPENDENCY BUILDING
# ============================================================================
# Unlike versioned containers that build dependencies at Docker build time,
# the flex container builds dependencies at runtime. This allows flexibility
# to test different branches/tags that may have different dependency requirements.
#
# Dependencies are built if missing/empty or when Composer manifests change,
# supporting mounted volumes with pre-built dependencies or cached builds.
# Separate checks allow npm builds even when vendor already exists (or vice versa).
NEED_COMPOSER_BUILD=false
NEED_NPM_BUILD=false
RAN_ANY_BUILD=false

if [[ -f /var/www/localhost/htdocs/auto_configure.php ]] && [[ "${FORCE_NO_BUILD_MODE}" != "yes" ]]; then
    OPENEMR_ROOT=/var/www/localhost/htdocs/openemr
    COMPOSER_MANIFEST_HASH_FILE="${OPENEMR_ROOT}/vendor/.composer-manifest.sha256"
    COMPOSER_INSTALL_PROFILE=production
    if [[ "${DEVELOPER_TOOLS:-}" = "yes" ]]; then
        COMPOSER_INSTALL_PROFILE=development
    fi
    COMPOSER_MANIFEST_HASH=$(
        {
            printf '%s\n' "${COMPOSER_INSTALL_PROFILE}"
            sha256sum "${OPENEMR_ROOT}/composer.json" "${OPENEMR_ROOT}/composer.lock"
        } | sha256sum | cut -d ' ' -f 1
    )
    INSTALLED_COMPOSER_MANIFEST_HASH=""
    if [[ -f "${COMPOSER_MANIFEST_HASH_FILE}" ]]; then
        IFS= read -r INSTALLED_COMPOSER_MANIFEST_HASH < "${COMPOSER_MANIFEST_HASH_FILE}" || true
    fi

    # Check if Composer dependencies are missing, empty, or out of date.
    if [[ ! -d "${OPENEMR_ROOT}/vendor" ]] || { [[ -d "${OPENEMR_ROOT}/vendor" ]] && [[ -z "$(ls -A "${OPENEMR_ROOT}/vendor" || true)" ]]; } ||
       [[ "${COMPOSER_MANIFEST_HASH}" != "${INSTALLED_COMPOSER_MANIFEST_HASH}" ]]; then
        NEED_COMPOSER_BUILD=true
    fi

    # Check if npm build is needed (node_modules missing/empty OR public missing/empty)
    if [[ ! -d /var/www/localhost/htdocs/openemr/node_modules ]] || { [[ -d /var/www/localhost/htdocs/openemr/node_modules ]] && [[ -z "$(ls -A /var/www/localhost/htdocs/openemr/node_modules || true)" ]]; } ||
       [[ ! -d /var/www/localhost/htdocs/openemr/public ]] || { [[ -d /var/www/localhost/htdocs/openemr/public ]] && [[ -z "$(ls -A /var/www/localhost/htdocs/openemr/public || true)" ]]; }; then
        NEED_NPM_BUILD=true
    fi
fi

if [[ "${NEED_COMPOSER_BUILD}" = "true" ]] || [[ "${NEED_NPM_BUILD}" = "true" ]]; then
    cd /var/www/localhost/htdocs/openemr

    # Install PHP dependencies if needed
    if [[ "${NEED_COMPOSER_BUILD}" = "true" ]]; then
        # Try to configure a GitHub token for composer to avoid rate limiting.
        # Returns 0 on success, 1 on failure.
        try_github_token() {
            local token="$1"
            local token_desc="$2"

            local rate_limit_response
            local rate_limit
            local rate_limit_message

            rate_limit_response=$(curl -s -H "Authorization: token ${token}" https://api.github.com/rate_limit)
            rate_limit=$(jq '.rate.remaining' <<< "${rate_limit_response}")
            rate_limit_message=$(jq '.message' <<< "${rate_limit_response}")

            printf 'Message received from api request is "%s"\n' "${rate_limit_message}"
            printf 'Number of github api requests remaining is "%s"\n' "${rate_limit}"

            # Validate the response
            if [[ ${rate_limit_message} = '"Bad credentials"' ]]; then
                echo "${token_desc} is bad, so did not work"
                return 1
            elif [[ -z ${rate_limit} ]]; then
                echo "github token rate limit is empty, so did not work"
                return 1
            elif [[ ${rate_limit} = *[!0-9]* ]]; then
                printf 'github token rate limit is not an integer ("%s")\n' "${rate_limit}"
                return 1
            elif (( rate_limit < 100 )); then
                echo "${token_desc} rate limit is now < 100, so did not work"
                return 1
            fi

            # Token is valid, configure composer
            if composer config --global --auth github-oauth.github.com "${token}"; then
                echo "${token_desc} worked"
                return 0
            fi

            echo "${token_desc} did not work"
            return 1
        }

        token_configured=false

        # if there is a raw github composer token supplied, then try to use it
        if [[ -n ${GITHUB_COMPOSER_TOKEN} ]]; then
            echo 'trying raw github composer token'
            # shellcheck disable=SC2310
            if try_github_token "${GITHUB_COMPOSER_TOKEN}" 'raw github composer token'; then
                token_configured=true
            fi
        fi

        # if there is no raw github composer token supplied or it was invalid, try a base64 encoded one (if it was supplied)
        if [[ ${token_configured} != true && -n ${GITHUB_COMPOSER_TOKEN_ENCODED} ]]; then
            echo 'trying encoded github composer token'
            decoded_token=$(base64 -d <<< "${GITHUB_COMPOSER_TOKEN_ENCODED}")
            # shellcheck disable=SC2310
            if try_github_token "${decoded_token}" 'encoded github composer token'; then
                token_configured=true
            fi
        fi

        # if there is no raw github composer token and/or base64 encoded one supplied or they were invalid, then try a character code encoded one (if it was supplied)
        if [[ ${token_configured} != true && -n ${GITHUB_COMPOSER_TOKEN_ENCODED_ALTERNATE} ]]; then
            echo 'trying alternate encoded github composer token'
            # Word splitting is intentional here to convert space-separated string to array
            # shellcheck disable=SC2206
            codes=(${GITHUB_COMPOSER_TOKEN_ENCODED_ALTERNATE})
            decoded_token=$(printf '%b' "$(printf '\\%03o' "${codes[@]}")")
            # shellcheck disable=SC2310
            if try_github_token "${decoded_token}" 'alternate encoded github composer token'; then
                token_configured=true
            fi
        fi

        # install php dependencies
        flex_timing 'composer install start'
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        if [[ "${DEVELOPER_TOOLS}" = "yes" ]]; then
            composer_install_with_retry
        else
            composer_install_with_retry --no-dev
        fi
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        printf '%s\n' "${COMPOSER_MANIFEST_HASH}" > "${COMPOSER_MANIFEST_HASH_FILE}"
        flex_timing 'composer install done'
        RAN_ANY_BUILD=true
    fi

    # Install frontend dependencies and build if needed
    if [[ "${NEED_NPM_BUILD}" = "true" ]] && [[ -f /var/www/localhost/htdocs/openemr/package.json ]]; then
        # In Alpine 3.14+, npm needs non-root ownership on a few paths it writes
        # into ('node_modules', 'ccdaservice/node_modules', 'public'); pre-chown
        # them to apache:1000 before running install.
        if [[ -d node_modules ]]; then
            chown -R apache:1000 node_modules
        fi
        if [[ -d ccdaservice/node_modules ]]; then
            chown -R apache:1000 ccdaservice/node_modules
        fi
        if [[ -d public ]]; then
            chown -R apache:1000 public
        fi
        flex_timing 'npm install (root) start (includes napa postinstall)'
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        npm install
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        flex_timing 'npm install (root) done'
        # build css
        flex_timing 'npm run build (webpack) start'
        npm run build
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        flex_timing 'npm run build (webpack) done'
        RAN_ANY_BUILD=true
    fi

    if [[ "${NEED_NPM_BUILD}" = "true" ]] && [[ -f /var/www/localhost/htdocs/openemr/ccdaservice/package.json ]]; then
        # install ccdaservice
        flex_timing 'npm install (ccdaservice) start'
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        cd /var/www/localhost/htdocs/openemr/ccdaservice
        npm install --allow-git=all
        cd /var/www/localhost/htdocs/openemr
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        flex_timing 'npm install (ccdaservice) done'
        RAN_ANY_BUILD=true
    fi

    # clean up and optimize (only if we ran any builds)
    if [[ "${RAN_ANY_BUILD}" = "true" ]]; then
        flex_timing 'phing + dump-autoload start'
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        composer global require phing/phing
        /root/.composer/vendor/bin/phing vendor-clean
        /root/.composer/vendor/bin/phing assets-clean
        composer global remove phing/phing

        # optimize
        composer dump-autoload --optimize --apcu
        [[ "${AUTHORITY}" = "yes" ]] && update_leader_heartbeat
        flex_timing 'phing + dump-autoload done'
    fi

    cd /var/www/localhost/htdocs
fi

# Two-pass kcov-wrapper.sh sets FLEX_BUILD_ONLY=yes on its first pass so the
# heavy build (composer + npm + napa + webpack + phing) runs OUTSIDE kcov.
# It then re-invokes openemr.sh under kcov with FORCE_NO_BUILD_MODE=yes so
# the build block above short-circuits. Avoids kcov's ptrace following
# webpack's worker tree (openemr-devops#797).
if [[ "${FLEX_BUILD_ONLY:-}" = "yes" ]]; then
    # ssl.sh was forked above (line ~575) and we'd normally wait on SSL_PID
    # near the end of the script. Wait here so pass 1 doesn't leave a
    # cert-generating subprocess running while pass 2 forks its own ssl.sh.
    if [[ -n "${SSL_PID:-}" ]] && ! wait "${SSL_PID}" 2>/dev/null; then
        echo "Warning: ssl.sh failed in FLEX_BUILD_ONLY mode (continuing)"
    fi
    unset SSL_PID
    flex_timing 'build-only mode exit'
    exit 0
fi

if [[ "${SWARM_WAIT_DEFERRED}" = "yes" ]]; then
    wait_for_swarm_completion
    SWARM_WAIT_DEFERRED=no
    prepare_swarm_leader
fi

if [[ "${AUTHORITY}" = "yes" ]] ||
   [[ "${SWARM_MODE}" != "yes" ]]; then
    if [[ -f /var/www/localhost/htdocs/auto_configure.php ]] &&
       [[ "${EASY_DEV_MODE}" != "yes" ]]; then
        chmod 666 /var/www/localhost/htdocs/openemr/sites/default/sqlconf.php
    fi
fi

# Set ownership to apache user (optimized: use {} + for batch operations)
if [[ -f /var/www/localhost/htdocs/auto_configure.php ]]; then
    # Use {} + instead of {} \; to batch chown operations for better performance
    find /var/www/localhost/htdocs/openemr/ -name ".git" -prune -o -exec chown apache:apache {} + 2>/dev/null || true
fi

CONFIG=$(php -r "require_once('/var/www/localhost/htdocs/openemr/sites/default/sqlconf.php'); echo \$config;")
if [[ "${AUTHORITY}" = "no" ]] &&
   [[ "${CONFIG}" = "0" ]]; then
    echo "Critical failure! An OpenEMR worker is trying to run on a missing configuration."
    echo " - Is this due to a Kubernetes grant hiccup?"
    echo "The worker will now terminate."
    exit 1
fi

# key/cert management (if key/cert exists in /root/certs/.. and not in sites/default/documents/certificates, then it will be copied into it)
#  current use case is bringing in as secret(s) in kubernetes, but can bring in as shared volume or directly brought in during docker build
#   dir structure:
#    /root/certs/mysql/server/mysql-ca (supported)
#    /root/certs/mysql/client/mysql-cert (supported)
#    /root/certs/mysql/client/mysql-key (supported)
#    /root/certs/couchdb/couchdb-ca (supported)
#    /root/certs/couchdb/couchdb-cert (supported)
#    /root/certs/couchdb/couchdb-key (supported)
#    /root/certs/ldap/ldap-ca (supported)
#    /root/certs/ldap/ldap-cert (supported)
#    /root/certs/ldap/ldap-key (supported)
#    /root/certs/redis/.. (not yet supported)
# Helper that copies certificate files from /root/certs/<service>/ into
# the sites/certificates dir. Runs on every container start.
#
# Copy conditions — all three must hold:
#   -f "${src}"  : source file exists (service didn't mount this cert)
#   -s "${src}"  : source non-empty (defends against a partial Secret
#                  projection where the key is created but the data
#                  hasn't landed yet — copying a 0-byte cert would
#                  break TLS silently)
#   ! cmp -s     : source content differs from destination — on a
#                  steady-state restart with no rotation, cmp -s
#                  returns 0 and the copy is skipped. This closes the
#                  cert-rotation path: the previous "! -f dst" guard
#                  meant that once the sites copy existed, no
#                  subsequent Secret rotation could overwrite it —
#                  openemr kept reading the stale first-boot cert
#                  indefinitely. Common failure shape in k8s with
#                  cert-manager + stakater/reloader: Secret rotates,
#                  pod rolls, pod reads stale cached cert from the
#                  sites PVC, mTLS handshake uses the old cert,
#                  connection breaks on the next CA rotation.
#
# Failure propagation: `set -e` is in effect for this script. When this
# function reaches the cp, a cp failure (read-only sites volume, disk
# full, permission denied, EACCES on the Secret mount, etc.) aborts
# startup with cp's own error on stderr — half-copied cert material is
# worse than failing loud. Benign paths (source absent, empty, or
# identical to dst) return 0 so they don't trip `set -e` at bare call
# sites; callers interested in whether a copy actually happened read
# the LAST_COPIED side-effect flag.
#
# Prints "copied over <name>" ONLY after cp succeeds — never before,
# since set -e would turn the pre-cp log line into a lie about state
# that didn't happen.
LAST_COPIED=0
cp_cert_file() {
    local subdir="${1}"   # e.g. mysql/server, couchdb, ldap
    local name="${2}"     # e.g. mysql-ca
    local src="/root/certs/${subdir}/${name}"
    local dst="/var/www/localhost/htdocs/openemr/sites/default/documents/certificates/${name}"
    LAST_COPIED=0
    if [[ ! -f "${src}" || ! -s "${src}" ]] || cmp -s "${src}" "${dst}"; then
        return 0
    fi
    # Atomic replace via sibling mktemp + rename. See the matching
    # block in docker/release/openemr.sh for the full rationale —
    # removes the concurrent-reader-sees-partial and crash-mid-cp
    # races; mktemp's random suffix closes the symlink-prediction
    # TOCTOU vs a `.tmp.$$` form. The chmod flex applies to mysql
    # certs happens in a later gated block (around line ~1170)
    # against the final dst, so no chmod on tmp needed here.
    local tmp
    tmp=$(mktemp "$(dirname "${dst}")/.cert.${name}.XXXXXXXX")
    cp "${src}" "${tmp}"
    mv "${tmp}" "${dst}"
    echo "copied over ${name}"
    LAST_COPIED=1
}

# for specific issue in docker and kubernetes that is required for successful openemr adodb/laminas connections
MYSQLCA=false
MYSQLCERT=false
MYSQLKEY=false
cp_cert_file mysql/server mysql-ca
if ((LAST_COPIED)); then MYSQLCA=true; fi
cp_cert_file mysql/server mysql-cert
if ((LAST_COPIED)); then MYSQLCERT=true; fi
cp_cert_file mysql/server mysql-key
if ((LAST_COPIED)); then MYSQLKEY=true; fi

# couchdb + ldap copies don't need flag tracking downstream — just run.
cp_cert_file couchdb couchdb-ca
cp_cert_file couchdb couchdb-cert
cp_cert_file couchdb couchdb-key

cp_cert_file ldap    ldap-ca
cp_cert_file ldap    ldap-cert
cp_cert_file ldap    ldap-key

if [[ "${AUTHORITY}" = "yes" ]]; then
    if [[ "${CONFIG}" = "0" ]] &&
       [[ "${MYSQL_HOST}" != "" ]] &&
       [[ "${MYSQL_ROOT_PASS}" != "" ]] &&
       [[ "${EMPTY}" != "yes" ]] &&
       [[ "${MANUAL_SETUP}" != "yes" ]]; then

        echo "Running quick setup!"
        setup_retries=0
        setup_delay=1
        # shellcheck disable=SC2310  # set -e behavior in conditionals is intentional
        while ! auto_setup; do
            (( setup_retries++ ))
            if [[ ${setup_retries} -eq 1 ]]; then
            echo "Couldn't set up. Any of these reasons could be what's wrong:"
            echo " - You didn't spin up a MySQL container or connect your OpenEMR container to a mysql instance"
            echo " - MySQL is still starting up and wasn't ready for connection yet"
                echo " - The MySQL credentials were incorrect"
            elif [[ ${setup_retries} -le 5 ]]; then
                echo "Retrying setup (attempt ${setup_retries})..."
            fi
            # Use shorter initial delay, increase gradually (1s -> 2s)
            sleep "${setup_delay}"
            if [[ ${setup_retries} -lt 3 ]]; then
                setup_delay=1
            else
                setup_delay=2
            fi
        done
        echo "Setup Complete!"
    fi
fi

if [[ "${AUTHORITY}" = "yes" ]] &&
   [[ "${CONFIG}" = "1" ]] &&
   [[ "${MANUAL_SETUP}" != "yes" ]] &&
   [[ "${EASY_DEV_MODE}" != "yes" ]] &&
   [[ "${EMPTY}" != "yes" ]]; then
    # OpenEMR has been configured

    if [[ -f /var/www/localhost/htdocs/auto_configure.php ]]; then
        cd /var/www/localhost/htdocs/openemr/
        # This section only runs once after above configuration since auto_configure.php gets removed after this script
        echo "Setting file/dir permissions to 400/500 (optimized batch operations)"

        PERM_START=$(date +%s.%N 2>/dev/null || date +%s)

        # Optimized: Set all directories to 500 (batch operation using {} +)
        # Exclude sites/default/documents as it needs different permissions
        find . -type d -not -path "./sites/default/documents/*" -not -perm 500 -exec chmod 500 {} + 2>/dev/null || true

        # Optimized: Set all files to 400 (batch operation using {} +)
        # Exclude sites/default/documents and openemr.sh
        find . -type f -not -path "./sites/default/documents/*" -not -path './openemr.sh' -not -perm 400 -exec chmod 400 {} + 2>/dev/null || true

        echo "Default file permissions set, allowing writing to specific directories"
        chmod 700 /var/www/localhost/htdocs/openemr.sh 2>/dev/null || true

        # Set documents directory permissions (batch operation)
        if [[ -d sites/default/documents ]]; then
            find sites/default/documents -not -perm 700 -exec chmod 700 {} + 2>/dev/null || true
        fi

        PERM_END=$(date +%s.%N 2>/dev/null || date +%s)
        PERM_DURATION=0
        if command -v python3 >/dev/null 2>&1; then
            PERM_DURATION=$(python3 -c "print(round(${PERM_END} - ${PERM_START}, 2))" 2>/dev/null || echo "0")
        else
            PERM_DURATION=$((PERM_END - PERM_START))
        fi
        if [[ "${PERM_DURATION}" != "0" ]]; then
            echo "[TIMING] File permissions took ${PERM_DURATION}s"
        fi

        echo "Removing remaining setup scripts"
        # Remove all setup scripts
        rm -f admin.php acl_upgrade.php setup.php sql_patch.php sql_upgrade.php ippf_upgrade.php
        echo "Setup scripts removed, we should be ready to go now!"
        cd /var/www/localhost/htdocs/
    fi
fi

if [[ -f /var/www/localhost/htdocs/auto_configure.php ]]; then
    if [[ "${EASY_DEV_MODE_NEW}" = "yes" ]] || [[ "${INSANE_DEV_MODE}" = "yes" ]]; then
        # need to copy this script somewhere so the easy/insane dev environment can use it
        cp /var/www/localhost/htdocs/auto_configure.php /root/
        # save couchdb initial data folder to support devtools snapshots
        rsync --recursive --links /couchdb/data /couchdb/original/
    fi
    # trickery to support devtools in insane dev environment (note the easy dev does this with a shared volume)
    if [[ "${INSANE_DEV_MODE}" = "yes" ]]; then
        mkdir /openemr
        rsync --recursive --links /var/www/localhost/htdocs/openemr/sites /openemr/
    fi
fi

if ${MYSQLCA} ; then
    # for specific issue in docker and kubernetes that is required for successful openemr adodb/laminas connections
    echo "adjusted permissions for mysql-ca"
    chmod 744 /var/www/localhost/htdocs/openemr/sites/default/documents/certificates/mysql-ca
fi
if ${MYSQLCERT} ; then
    # for specific issue in docker and kubernetes that is required for successful openemr adodb/laminas connections
    echo "adjusted permissions for mysql-cert"
    chmod 744 /var/www/localhost/htdocs/openemr/sites/default/documents/certificates/mysql-cert
fi
if ${MYSQLKEY} ; then
    # for specific issue in docker and kubernetes that is required for successful openemr adodb/laminas connections
    echo "adjusted permissions for mysql-key"
    chmod 744 /var/www/localhost/htdocs/openemr/sites/default/documents/certificates/mysql-key
fi

if [[ "${AUTHORITY}" = "yes" ]] &&
   [[ "${SWARM_MODE}" = "yes" ]] &&
   [[ -f /var/www/localhost/htdocs/auto_configure.php ]]; then
    # Set flag that the docker-leader configuration is complete
    touch /var/www/localhost/htdocs/openemr/sites/docker-completed
    rm -f /var/www/localhost/htdocs/openemr/sites/docker-leader /var/www/localhost/htdocs/openemr/sites/docker-leader.[0-9]*
fi

# ensure the auto_configure.php script has been removed (unless in MANUAL_SETUP mode)
if [[ "${MANUAL_SETUP}" != "yes" ]]; then
rm -f /var/www/localhost/htdocs/auto_configure.php
fi

if [[ "${REDIS_SERVER}" != "" ]] &&
   [[ ! -f /etc/php-redis-configured ]]; then

    # Wait for Redis to be available before configuring sessions.
    # If Redis is configured but unreachable, fail loudly rather than silently
    # falling back to file sessions (which would break downstream orchestration).
    # shellcheck disable=SC2310  # set -e behavior in conditionals is intentional
    if ! wait_for_redis; then
        echo "ERROR: Redis server '${REDIS_SERVER}' is configured but not reachable after retries. Exiting."
        exit 1
    fi

    # Support the following redis auth:
    #   No username and No password set (using redis default user with nopass set)
    #   Both username and password set (using the redis user and pertinent password)
    #   Only password set (using redis default user and pertinent password)
    #   NOTE that only username set is not supported (in this case will ignore the username
    #      and use no username and no password set mode)
    # REDIS_SERVER may be "host" or "host:port"; avoid double port (tcp://host:6379:6379)
    if [[ "${REDIS_SERVER}" == *:* ]]; then
        REDIS_PATH="tcp://${REDIS_SERVER}"
    else
        REDIS_PATH="tcp://${REDIS_SERVER}:6379"
    fi
    if [[ "${REDIS_USERNAME}" != "" ]] &&
       [[ "${REDIS_PASSWORD}" != "" ]]; then
        echo "redis setup with username and password"
        REDIS_PATH="${REDIS_PATH}?auth[user]=${REDIS_USERNAME}&auth[pass]=${REDIS_PASSWORD}"
    elif [[ "${REDIS_PASSWORD}" != "" ]]; then
        echo "redis setup with password"
        # only a password, thus using the default user which redis has set a password for
        REDIS_PATH="${REDIS_PATH}?auth[pass]=${REDIS_PASSWORD}"
    else
        # no user or password, thus using the default user which is set to nopass in redis
        # so just keeping original REDIS_PATH: REDIS_PATH="${REDIS_PATH}"
        echo "redis setup"
    fi

    # Configure PHP to use Redis for sessions via conf.d include file
    {
        printf 'session.save_handler = redis\n'
        printf 'session.save_path = "%s"\n' "${REDIS_PATH}"
    } > "/etc/php${PHP_VERSION_ABBR?}/conf.d/99-redis-sessions.ini"

    # Verify configuration was applied correctly
    ACTUAL_HANDLER=$(php -r "echo ini_get('session.save_handler');")
    ACTUAL_PATH=$(php -r "echo ini_get('session.save_path');")

    if [[ "${ACTUAL_HANDLER}" != "redis" ]]; then
        echo "ERROR: Failed to configure session.save_handler. Expected 'redis', got '${ACTUAL_HANDLER}'"
        exit 1
    fi

    if [[ "${ACTUAL_PATH}" != "${REDIS_PATH}" ]]; then
        echo "ERROR: Failed to configure session.save_path. Expected '${REDIS_PATH}', got '${ACTUAL_PATH}'"
        exit 1
    fi

    echo "Redis session configuration verified successfully"

    # Ensure only configure this one time
    touch /etc/php-redis-configured
fi

# ============================================================================
# PHP EXTENSION CONFIGURATION (Coverage/Debug/Performance)
# ============================================================================
# Configure PHP extensions based on the requested mode:
#   - PCOV_ON=1: Lightweight code coverage (pcov), opcache enabled but no JIT
#   - XDEBUG_ON/XDEBUG_IDE_KEY: Full debugging (xdebug), opcache disabled
#   - Neither: Maximum performance with opcache JIT
#
# Note: PCOV and XDebug are mutually exclusive. PCOV takes precedence if both
# are set, as it's typically used in CI where only coverage is needed.

if [[ "${PCOV_ON}" = true ]]; then
   # PCOV mode: lightweight coverage collection
   # PCOV works with opcache but NOT with JIT (JIT interferes with coverage)
   sh pcov.sh
   if [[ ! -f /etc/php-opcache-jit-configured ]]; then
      # Keep opcache enabled but disable JIT for coverage accuracy
      echo "opcache.jit=off" >> "/etc/php${PHP_VERSION_ABBR?}/php.ini"
      touch /etc/php-opcache-jit-configured
   fi
elif [[ "${XDEBUG_IDE_KEY}" != "" ]] || [[ "${XDEBUG_ON}" = 1 ]]; then
   # XDebug mode: full debugging and profiling support
   sh xdebug.sh
   # XDebug requires opcache to be disabled
   if [[ ! -f /etc/php-opcache-jit-configured ]]; then
      echo "opcache.enable=0" >> "/etc/php${PHP_VERSION_ABBR?}/php.ini"
      touch /etc/php-opcache-jit-configured
   fi
else
   # Performance mode: opcache with JIT for maximum speed
   # Note: opcache is already enabled, just adding JIT settings
   if [[ ! -f /etc/php-opcache-jit-configured ]]; then
      {
        echo "opcache.jit=tracing"
        echo "opcache.jit_buffer_size=100M"
      } >> "/etc/php${PHP_VERSION_ABBR?}/php.ini"
      touch /etc/php-opcache-jit-configured
   fi
fi

# ============================================================================
# WAIT FOR SSL CERTIFICATE GENERATION
# ============================================================================
# Ensure SSL certificate generation completes before starting Apache.
# For leaders, ssl.sh failure should fail the script; for followers, tolerate failures.
if [[ -n "${SSL_PID:-}" ]] && ! wait "${SSL_PID}" 2>/dev/null; then
    [[ "${AUTHORITY}" = "yes" ]] && exit 1
    echo "Warning: Could not configure SSL certificates (may be read-only)"
fi
unset SSL_PID

echo
echo "Love OpenEMR? You can now support the project via the open collective:"
echo " > https://opencollective.com/openemr/donate"
echo

if [[ "${OPERATOR}" = "yes" ]]; then
    flex_timing 'apache exec'
    echo 'Starting apache!'
    # FLEX_SKIP_APACHE_EXEC is set by kcov-wrapper.sh's pass 2 so kcov can
    # see the script exit cleanly and finalize its coverage buffer; if we
    # exec apache here, bash gets replaced and kcov never gets the exit
    # signal (openemr-devops#797). Wrapper execs apache itself afterward.
    if [[ "${FLEX_SKIP_APACHE_EXEC:-}" = "yes" ]]; then
        exit 0
    fi
    exec /usr/sbin/httpd -D FOREGROUND
fi

echo 'OpenEMR configuration tasks have concluded.'
