#!/usr/bin/env bash
# ============================================================================
# OpenEMR Container Functional Test Suite
# ============================================================================
# This script runs comprehensive functional tests for OpenEMR container
# functionality including installation, configuration, and various deployment
# scenarios.
#
# Usage: ./test_suite.sh [--test TEST_NAME] [--verbose] [--keep-containers]
# ============================================================================

set -euo pipefail
# macOS ships Bash 3.2, which lacks inherit_errexit and keeps its old behavior.
shopt -s inherit_errexit 2>/dev/null || true

# ============================================================================
# CONFIGURATION
# ============================================================================

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_NAME="${PROJECT_NAME:-openemr-test}"
RESULTS_DIR="${RESULTS_DIR:-${SCRIPT_DIR}/test_results}"
TIMESTAMP=$(date +%Y%m%d_%H%M%S)
RESULT_FILE="${RESULTS_DIR}/test_results_${TIMESTAMP}.txt"
LOG_FILE="${RESULTS_DIR}/test_log_${TIMESTAMP}.txt"
mkdir -p "${RESULTS_DIR}"

# Test configuration
# Note: Using DOCKERFILE_CONTEXT instead of DOCKER_CONTEXT to avoid conflict with Docker CLI's context variable
DOCKERFILE_CONTEXT="${DOCKERFILE_CONTEXT:-${DOCKER_CONTEXT:-../release}}"
IMAGE_TAG="${IMAGE_TAG:-openemr:release-test}"
KEEP_CONTAINERS="${KEEP_CONTAINERS:-no}"
VERBOSE="${VERBOSE:-no}"

# Auto-detect container type from DOCKERFILE_CONTEXT path if VERSION not explicitly set
# This allows the test suite to automatically handle binary and flex containers
# If VERSION is already set (via environment variable or --version flag), use that value
# Otherwise, detect from the DOCKERFILE_CONTEXT path
if [[ -z "${VERSION:-}" ]]; then
    if [[ "${DOCKERFILE_CONTEXT}" == *"/binary"* ]]; then
        VERSION="binary"
    elif [[ "${DOCKERFILE_CONTEXT}" == *"/flex"* ]]; then
        VERSION="flex"
    else
        # Extract variant name from path (e.g., ../release -> release)
        VERSION=$(basename "${DOCKERFILE_CONTEXT}" 2>/dev/null || echo "release")
    fi
fi

# Flex container repository configuration (defaults to official OpenEMR repo)
# These can be overridden via environment variables when testing flex container
FLEX_REPOSITORY="${FLEX_REPOSITORY:-https://github.com/openemr/openemr.git}"
FLEX_REPOSITORY_BRANCH="${FLEX_REPOSITORY_BRANCH:-master}"

# Test directories (relative to script directory)
TESTS_DIR="${SCRIPT_DIR}/tests"

# Colors for output (using tput for better portability, with ANSI fallback)
if [[ -t 1 ]] && command -v tput >/dev/null 2>&1; then
    RED=$(tput setaf 1)
    GREEN=$(tput setaf 2)
    YELLOW=$(tput bold; tput setaf 3)
    BLUE=$(tput setaf 4)
    CYAN=$(tput setaf 6)
    NC=$(tput sgr0) # No Color
else
    # Fallback to ANSI codes
    RED='\033[0;31m'
    GREEN='\033[0;32m'
    YELLOW='\033[1;33m'
    BLUE='\033[0;34m'
    CYAN='\033[0;36m'
    NC='\033[0m' # No Color
fi

# Test results tracking
TESTS_PASSED=0
TESTS_FAILED=0
TESTS_SKIPPED=0
FAILED_TESTS=()

# ============================================================================
# HELPER FUNCTIONS
# ============================================================================

log_info() {
    echo -e "${BLUE}ℹ${NC} $*" | tee -a "${LOG_FILE}"
}

log_success() {
    echo -e "${GREEN}✓${NC} $*" | tee -a "${LOG_FILE}"
}

log_warning() {
    echo -e "${YELLOW}⚠${NC} $*" | tee -a "${LOG_FILE}"
}

log_error() {
    echo -e "${RED}✗${NC} $*" | tee -a "${LOG_FILE}"
}

log_section() {
    echo "" | tee -a "${LOG_FILE}"
    echo "============================================================================" | tee -a "${LOG_FILE}"
    echo "$*" | tee -a "${LOG_FILE}"
    echo "============================================================================" | tee -a "${LOG_FILE}"
}

log_test_start() {
    local test_name="$1"
    echo "" | tee -a "${LOG_FILE}"
    echo -e "${CYAN}▶ Testing: ${test_name}${NC}" | tee -a "${LOG_FILE}"
}

log_test_result() {
    local test_name="$1"
    local result="$2"
    local message="${3:-}"

    if [[ "${result}" = "PASS" ]]; then
        log_success "PASS: ${test_name}${message:+ - ${message}}"
        TESTS_PASSED=$((TESTS_PASSED + 1))
        echo "PASS: ${test_name}${message:+ - ${message}}" >> "${RESULT_FILE}"
    elif [[ "${result}" = "FAIL" ]]; then
        log_error "FAIL: ${test_name}${message:+ - ${message}}"
        TESTS_FAILED=$((TESTS_FAILED + 1))
        FAILED_TESTS+=("${test_name}")
        echo "FAIL: ${test_name}${message:+ - ${message}}" >> "${RESULT_FILE}"
    elif [[ "${result}" = "SKIP" ]]; then
        log_warning "SKIP: ${test_name}${message:+ - ${message}}"
        TESTS_SKIPPED=$((TESTS_SKIPPED + 1))
        echo "SKIP: ${test_name}${message:+ - ${message}}" >> "${RESULT_FILE}"
    fi
}

# Wait for container to be healthy with progress updates
wait_for_healthy() {
    local container_name="$1"
    local max_wait="${2:-300}"  # Default 5 minutes
    local waited=0
    local last_progress=0
    local progress_interval=30  # Show progress every 30 seconds

    log_info "Waiting for container ${container_name} to become healthy (max ${max_wait}s)..."

    while [[ "${waited}" -lt "${max_wait}" ]]; do
        local health_status
        health_status=$(docker inspect "${container_name}" --format '{{.State.Health.Status}}' 2>/dev/null || echo "starting")

        if [[ "${health_status}" = "healthy" ]]; then
            log_success "Container ${container_name} is now healthy (took ${waited}s)"
            return 0
        elif [[ "${health_status}" = "unhealthy" ]]; then
            log_error "Container ${container_name} is unhealthy"
            docker logs "${container_name}" --tail 50 2>&1 | tee -a "${LOG_FILE}" || true
            return 1
        fi

        # Show progress every progress_interval seconds
        if [[ $((waited - last_progress)) -ge "${progress_interval}" ]]; then
            log_info "Still waiting... (${waited}s/${max_wait}s) - Status: ${health_status}"
            last_progress=${waited}
            # Show recent logs to keep user informed
            docker logs "${container_name}" --tail 5 2>&1 | sed 's/^/  > /' | tee -a "${LOG_FILE}" || true
        fi

        sleep 2
        waited=$((waited + 2))
    done

    # Get final health status and detailed healthcheck info for diagnostics
    local final_status
    final_status=$(docker inspect "${container_name}" --format '{{.State.Health.Status}}' 2>/dev/null || echo "unknown")
    log_error "Container ${container_name} did not become healthy within ${max_wait}s (final status: ${final_status})"

    # Show healthcheck details if available
    local health_log
    health_log=$(docker inspect "${container_name}" --format '{{json .State.Health}}' 2>/dev/null || echo "")
    if [[ -n "${health_log}" && "${health_log}" != "null" ]]; then
        log_info "Healthcheck details: ${health_log}"
        # Also show recent healthcheck log entries
        local health_entries
        health_entries=$(docker inspect "${container_name}" --format '{{range .State.Health.Log}}{{printf "ExitCode: %d, Output: %s\n" .ExitCode .Output}}{{end}}' 2>/dev/null | tail -5 || echo "")
        if [[ -n "${health_entries}" ]]; then
            log_info "Recent healthcheck attempts:"
            echo "${health_entries}" | sed 's/^/  /' | tee -a "${LOG_FILE}"
        fi
    fi

    docker logs "${container_name}" --tail 50 2>&1 | tee -a "${LOG_FILE}" || true
    return 1
}

# Wait for HTTP response
wait_for_http() {
    local url="$1"
    local max_wait="${2:-120}"
    local waited=0
    local http_code

    while [[ "${waited}" -lt "${max_wait}" ]]; do
        if http_code=$(curl -sfL -o /dev/null -w "%{http_code}" "${url}") && grep -q "200\|302" <<< "${http_code}"; then
            return 0
        fi
        sleep 2
        waited=$((waited + 2))
    done

    return 1
}

# Check if OpenEMR is configured
check_openemr_configured() {
    local container_name="$1"
    docker exec "${container_name}" php -r "
        require_once('/var/www/localhost/htdocs/openemr/sites/default/sqlconf.php');
        echo isset(\$config) && \$config ? '1' : '0';
    " 2>/dev/null || echo "0"
}

# Cleanup function
cleanup() {
    if [[ "${KEEP_CONTAINERS}" != "yes" ]]; then
        log_info "Cleaning up test containers and volumes..."
        # Clean up all test projects
        # Note: We don't use run_docker_compose here because cleanup runs in a trap
        # and we don't have the test directories available
        for project in fresh manual ssl redis swarm swarm-takeover k8s xdebug docs upgrade; do
            # Unset DOCKER_CONTEXT (Docker CLI variable) to avoid conflicts
            # We don't restore it because we use DOCKERFILE_CONTEXT internally, not DOCKER_CONTEXT
            unset DOCKER_CONTEXT
            docker compose -p "${PROJECT_NAME}-${project}" down --remove-orphans --volumes >/dev/null 2>&1 || true
        done
        # Also clean up any volumes that might have been created
        docker volume prune -f --filter "label=com.docker.compose.project=${PROJECT_NAME}" >/dev/null 2>&1 || true
    else
        log_info "Keeping containers (KEEP_CONTAINERS=yes)"
    fi
}

# Trap to ensure cleanup on exit
trap cleanup EXIT

# ============================================================================
# HELPER FUNCTIONS FOR TESTS
# ============================================================================

# Get absolute path for Dockerfile context (build directory)
get_docker_context_abs() {
    if [[ "${DOCKERFILE_CONTEXT}" = /* ]]; then
        # Already absolute, resolve any .. components
        (cd "${DOCKERFILE_CONTEXT}" && pwd) 2>/dev/null || echo "${DOCKERFILE_CONTEXT}"
    else
        # Relative path, resolve from script directory
        (cd "${SCRIPT_DIR}/${DOCKERFILE_CONTEXT}" && pwd) 2>/dev/null || echo "${SCRIPT_DIR}/${DOCKERFILE_CONTEXT}"
    fi
}

# Helper function to run docker compose commands with DOCKER_CONTEXT unset
# Docker Compose interprets DOCKER_CONTEXT env var as a Docker context name,
# so we need to unset it and use the context from docker-compose.yml instead
# shellcheck disable=SC2310  # Intentional: we handle errors explicitly in callers
run_docker_compose() {
    local project_name="$1"
    shift
    # Unset DOCKER_CONTEXT (Docker CLI variable) to avoid conflicts
    # We don't restore it because we use DOCKERFILE_CONTEXT internally, not DOCKER_CONTEXT
    unset DOCKER_CONTEXT
    docker compose -p "${project_name}" "$@"
    local exit_code=$?
    return "${exit_code}"
}

# Get flex-specific environment variables if testing flex container
# Uses FLEX_REPOSITORY and FLEX_REPOSITORY_BRANCH environment variables if set,
# otherwise defaults to the official OpenEMR repository and master branch
get_flex_env_vars() {
    local docker_context_abs
    docker_context_abs=$(get_docker_context_abs)
    if [[ "${docker_context_abs}" == *"/flex"* ]]; then
        local flex_repo="${FLEX_REPOSITORY:-https://github.com/openemr/openemr.git}"
        local flex_branch="${FLEX_REPOSITORY_BRANCH:-master}"
        echo "
      FLEX_REPOSITORY: ${flex_repo}
      FLEX_REPOSITORY_BRANCH: ${flex_branch}"
    else
        echo ""
    fi
}

# ============================================================================
# TEST FUNCTIONS
# ============================================================================

# Test 1: Fresh installation (auto-configure)
test_fresh_installation() {
    local test_name="Fresh Installation (Auto-Configure)"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/fresh_installation"
    mkdir -p "${test_dir}"

    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    # Create docker-compose.yml for this test
    cat > "${test_dir}/docker-compose.yml" <<EOF
services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123${flex_env_vars}
    ports:
      - "8080:80"
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:

networks:
  test-network:
    driver: bridge
EOF

    # Change to test directory before running docker compose
    # Docker Compose needs to be run from the directory containing docker-compose.yml
    cd "${test_dir}"

    log_info "Starting containers..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-fresh" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        cd - >/dev/null
        return 1
    fi
    cd - >/dev/null

    local container_name="${PROJECT_NAME}-fresh-openemr-1"

    # Wait for container to be healthy
    # shellcheck disable=SC2310
    if ! wait_for_healthy "${container_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Container did not become healthy"
        cd "${test_dir}"
        # shellcheck disable=SC2310  # Log retrieval and cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-fresh" -f docker-compose.yml logs openemr | tee -a "${LOG_FILE}" || true
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-fresh" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Check if OpenEMR is configured
    local config_status
    config_status=$(check_openemr_configured "${container_name}")

    # Check if we can access the login page
    local http_status
    http_status=$(curl -sL -o /dev/null -w "%{http_code}" "http://localhost:8080/interface/login/login.php" || echo "000")

    # Cleanup
    cd "${test_dir}"
    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-fresh" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if [[ "${config_status}" = "1" ]] && [[ "${http_status}" = "200" ]]; then
        log_test_result "${test_name}" "PASS" "OpenEMR configured and accessible"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "Config status: ${config_status}, HTTP status: ${http_status}"
        return 1
    fi
}

# Test 2: Manual setup mode
test_manual_setup() {
    local test_name="Manual Setup Mode"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/manual_setup"
    mkdir -p "${test_dir}"

    local docker_context_abs
    docker_context_abs=$(get_docker_context_abs)
    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MANUAL_SETUP: "yes"${flex_env_vars}
    ports:
      - "8081:80"
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    log_info "Starting containers..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-manual" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        cd - >/dev/null
        return 1
    fi

    local container_name="${PROJECT_NAME}-manual-openemr-1"

    # Wait for container to be healthy
    # shellcheck disable=SC2310
    if ! wait_for_healthy "${container_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Container did not become healthy"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-manual" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Check that auto_configure.php still exists (not removed)
    # Flex containers have it at /var/www/localhost/htdocs/auto_configure.php
    # Versioned containers have it at /var/www/localhost/htdocs/openemr/auto_configure.php
    local auto_config_exists
    if [[ "${docker_context_abs}" == *"/flex"* ]]; then
        auto_config_exists=$(docker exec "${container_name}" test -f /var/www/localhost/htdocs/auto_configure.php && echo "1" || echo "0")
    else
        auto_config_exists=$(docker exec "${container_name}" test -f /var/www/localhost/htdocs/openemr/auto_configure.php && echo "1" || echo "0")
    fi

    # Check that OpenEMR is NOT configured
    local config_status
    config_status=$(check_openemr_configured "${container_name}")

    # Cleanup
    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-manual" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if [[ "${auto_config_exists}" = "1" ]] && [[ "${config_status}" = "0" ]]; then
        log_test_result "${test_name}" "PASS" "Manual setup mode working correctly"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "Auto-config exists: ${auto_config_exists}, Config status: ${config_status}"
        return 1
    fi
}

# Test 3: SSL/TLS certificate configuration
test_ssl_configuration() {
    local test_name="SSL/TLS Certificate Configuration"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/ssl_configuration"
    mkdir -p "${test_dir}/certs"

    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    # Note: Container generates its own self-signed certificates
    # We don't mount /etc/ssl as read-only to allow container to create certs
    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123${flex_env_vars}
    ports:
      - "8443:443"
    healthcheck:
      test: ["CMD", "curl", "-kfsSLo", "/dev/null", "https://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    log_info "Starting containers..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-ssl" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        return 1
    fi

    local container_name="${PROJECT_NAME}-ssl-openemr-1"

    # shellcheck disable=SC2310
    if ! wait_for_healthy "${container_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Container did not become healthy"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-ssl" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Check if SSL is configured (container generates selfsigned.cert.pem and webserver.cert.pem symlink)
    local ssl_configured
    ssl_configured=$(docker exec "${container_name}" test -f /etc/ssl/certs/webserver.cert.pem && echo "1" || echo "0")

    # Try to access HTTPS
    local https_status
    https_status=$(curl -kfsL -o /dev/null -w "%{http_code}" "https://localhost:8443/" || echo "000")

    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-ssl" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if [[ "${ssl_configured}" = "1" ]] && [[ "${https_status}" = "200" ]] || [[ "${https_status}" = "302" ]]; then
        log_test_result "${test_name}" "PASS" "SSL configured and HTTPS accessible"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "SSL configured: ${ssl_configured}, HTTPS status: ${https_status}"
        return 1
    fi
}

# Test 4: Redis session handling
test_redis_sessions() {
    local test_name="Redis Session Handling"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/redis_sessions"
    mkdir -p "${test_dir}"

    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  redis:
    image: redis:7-alpine
    command: redis-server --appendonly yes
    healthcheck:
      test: ["CMD", "redis-cli", "ping"]
      interval: 10s
      timeout: 3s
      retries: 3
    volumes:
      - redis_data:/data
    networks:
      - test-network

  openemr:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
      redis:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123${flex_env_vars}
      REDIS_SERVER: redis:6379
    ports:
      - "8082:80"
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:
  redis_data:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    log_info "Starting containers..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-redis" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        cd - >/dev/null
        return 1
    fi

    local container_name="${PROJECT_NAME}-redis-openemr-1"

    # shellcheck disable=SC2310
    if ! wait_for_healthy "${container_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Container did not become healthy"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-redis" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Check if Redis session handler is configured
    # Redis config is written to conf.d/99-redis-sessions.ini, not php.ini directly
    # Binary container uses /usr/local/etc/php/conf.d/, standard containers use /etc/php${php_abbr}/conf.d/
    local redis_config_path
    if [[ "${VERSION}" = "binary" ]]; then
        redis_config_path="/usr/local/etc/php/conf.d/99-redis-sessions.ini"
    else
        local php_abbr
        php_abbr=$(docker exec "${container_name}" printenv PHP_VERSION_ABBR 2>/dev/null || echo "85")
        redis_config_path="/etc/php${php_abbr}/conf.d/99-redis-sessions.ini"
    fi
    local redis_configured
    redis_configured=$(docker exec "${container_name}" grep -q "session.save_handler = redis" "${redis_config_path}" 2>/dev/null && echo "1" || echo "0")

    # Check if php-redis-configured marker exists
    local redis_marker
    redis_marker=$(docker exec "${container_name}" test -f /etc/php-redis-configured && echo "1" || echo "0")

    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-redis" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if [[ "${redis_configured}" = "1" ]] && [[ "${redis_marker}" = "1" ]]; then
        log_test_result "${test_name}" "PASS" "Redis session handler configured"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "Redis configured: ${redis_configured}, Marker: ${redis_marker}"
        return 1
    fi
}

# Test 5: Swarm mode coordination
test_swarm_mode() {
    local test_name="Swarm Mode Coordination"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/swarm_mode"
    mkdir -p "${test_dir}"

    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr-leader:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123${flex_env_vars}
      SWARM_MODE: "yes"
    volumes:
      - swarm_sites:/var/www/localhost/htdocs/openemr/sites
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

  openemr-follower:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
      openemr-leader:
        condition: service_started
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      SWARM_MODE: "yes"
    volumes:
      - swarm_sites:/var/www/localhost/htdocs/openemr/sites
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:
  swarm_sites:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    log_info "Starting containers..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-swarm" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        cd - >/dev/null
        return 1
    fi

    local leader_name="${PROJECT_NAME}-swarm-openemr-leader-1"
    local follower_name="${PROJECT_NAME}-swarm-openemr-follower-1"

    # Wait for leader to be healthy
    # shellcheck disable=SC2310
    if ! wait_for_healthy "${leader_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Leader container did not become healthy"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-swarm" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Wait for follower to be healthy
    # shellcheck disable=SC2310
    if ! wait_for_healthy "${follower_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Follower container did not become healthy"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-swarm" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Check that docker-completed marker exists
    local completed_marker
    completed_marker=$(docker exec "${leader_name}" test -f /var/www/localhost/htdocs/openemr/sites/docker-completed && echo "1" || echo "0")

    # Check that leader has authority (check logs for "docker-leader" or check if it created the completion marker)
    # The leader should have created the docker-completed marker
    local leader_logs
    leader_logs=$(docker logs "${leader_name}" 2>&1 || true)
    local leader_authority
    if grep -q "docker-leader\|AUTHORITY=yes\|this instance is the leader" <<< "${leader_logs}"; then
        leader_authority="1"
    elif [[ "${completed_marker}" = "1" ]]; then
        # If completion marker exists, leader must have had authority
        leader_authority="1"
    else
        leader_authority="0"
    fi

    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-swarm" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if [[ "${completed_marker}" = "1" ]] && [[ "${leader_authority}" = "1" ]]; then
        log_test_result "${test_name}" "PASS" "Swarm mode coordination working"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "Completed marker: ${completed_marker}, Leader authority: ${leader_authority}"
        return 1
    fi
}

# Test 5b: Swarm mode leader takeover. The first container claims the leader
# lease with no database running, so its setup fails and it exits still
# holding the lease. Two followers with a shortened LEADER_TIMEOUT must see
# the lease go stale, exactly one must take over, and setup must complete.
# LEADER_TIMEOUT stays above the 60 s heartbeat the leader sends during
# auto-configure, so a slow install is not mistaken for a stale leader.
test_swarm_takeover() {
    local test_name="Swarm Mode Leader Takeover"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/swarm_takeover"
    mkdir -p "${test_dir}"

    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    local follower_service
    local follower_services=""
    for follower_service in openemr-a openemr-b; do
        follower_services+="
  ${follower_service}:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123${flex_env_vars}
      SWARM_MODE: \"yes\"
      LEADER_TIMEOUT: \"90\"
    volumes:
      - swarm_sites:/var/www/localhost/htdocs/openemr/sites
    healthcheck:
      test: [\"CMD\", \"curl\", \"-fsSLo\", \"/dev/null\", \"http://localhost/\"]
      start_period: 15m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network
"
    done

    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr-first:
    image: ${IMAGE_TAG}
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123${flex_env_vars}
      SWARM_MODE: "yes"
    volumes:
      - swarm_sites:/var/www/localhost/htdocs/openemr/sites
    networks:
      - test-network
${follower_services}
volumes:
  mysql_data:
  swarm_sites:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    local project="${PROJECT_NAME}-swarm-takeover"
    local first_name="${project}-openemr-first-1"
    local a_name="${project}-openemr-a-1"
    local b_name="${project}-openemr-b-1"

    swarm_takeover_fail() {
        log_test_result "${test_name}" "FAIL" "$1"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${project}" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
    }

    log_info "Starting the first container alone (no database yet)..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${project}" -f docker-compose.yml up -d --no-deps openemr-first 2>&1 | tee -a "${LOG_FILE}"; then
        swarm_takeover_fail "Failed to start the first container"
        return 1
    fi

    # With no database the first container claims the lease, starts setup,
    # fails to connect and exits while still holding the lease: a leader that
    # crashed before configuring anything. Flex builds from source first, so
    # allow for that.
    local -i waited=0
    local running
    while true; do
        running=$(docker inspect -f '{{.State.Running}}' "${first_name}" 2>/dev/null || true)
        [[ "${running}" = "true" ]] || break
        if (( waited >= 1800 )); then
            docker kill "${first_name}" >/dev/null 2>&1 || true
            break
        fi
        sleep 5
        waited+=5
    done
    # Capture logs before grepping: under pipefail, `docker logs | grep -q`
    # fails when grep exits early and docker logs gets SIGPIPE.
    local logs
    logs=$(docker logs "${first_name}" 2>&1 || true)
    if ! grep -q "This instance is the docker-leader (AUTHORITY=yes)" <<<"${logs}"; then
        swarm_takeover_fail "First container did not claim the leader lease"
        return 1
    fi
    log_info "First container claimed the lease and stopped without finishing setup"

    log_info "Starting the database and two followers (LEADER_TIMEOUT=90)..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${project}" -f docker-compose.yml up -d mysql openemr-a openemr-b 2>&1 | tee -a "${LOG_FILE}"; then
        swarm_takeover_fail "Failed to start the followers"
        return 1
    fi

    local name
    for name in "${a_name}" "${b_name}"; do
        # shellcheck disable=SC2310
        if ! wait_for_healthy "${name}" 900; then
            swarm_takeover_fail "${name} did not become healthy"
            return 1
        fi
    done

    local -i leaders=0 takeovers=0
    for name in "${a_name}" "${b_name}"; do
        logs=$(docker logs "${name}" 2>&1 || true)
        if grep -q "This instance is the docker-leader (AUTHORITY=yes)" <<<"${logs}"; then
            leaders+=1
        fi
        if grep -q "Current leader appears stale, attempting to take over" <<<"${logs}"; then
            takeovers+=1
        fi
    done

    local completed_marker leftover_leases
    completed_marker=$(docker exec "${a_name}" sh -c 'test -f /var/www/localhost/htdocs/openemr/sites/docker-completed && echo 1 || echo 0')
    leftover_leases=$(docker exec "${a_name}" sh -c 'ls /var/www/localhost/htdocs/openemr/sites/ | grep -c "^docker-leader" || true')

    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${project}" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if (( leaders == 1 && takeovers >= 1 )) && [[ "${completed_marker}" = "1" && "${leftover_leases}" = "0" ]]; then
        log_test_result "${test_name}" "PASS" "One follower took over from the stale leader"
        return 0
    fi
    log_test_result "${test_name}" "FAIL" "Leaders: ${leaders}, takeover attempts: ${takeovers}, completed marker: ${completed_marker}, leftover lease files: ${leftover_leases}"
    return 1
}

# Test 6: Kubernetes mode (admin/worker roles)
test_kubernetes_mode() {
    local test_name="Kubernetes Mode (Admin/Worker Roles)"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/kubernetes_mode"
    mkdir -p "${test_dir}"

    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr-admin:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123
      K8S: "admin"
    volumes:
      - k8s_sites:/var/www/localhost/htdocs/openemr/sites
    networks:
      - test-network

  openemr-worker:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
      openemr-admin:
        condition: service_completed_successfully
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      K8S: "worker"
    ports:
      - "8085:80"
    volumes:
      - k8s_sites:/var/www/localhost/htdocs/openemr/sites
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:
  k8s_sites:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    log_info "Starting containers..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-k8s" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        cd - >/dev/null
        return 1
    fi

    # Wait for admin to complete (it should exit after setup)
    local admin_name="${PROJECT_NAME}-k8s-openemr-admin-1"
    local admin_exit_code=1
    local waited=0
    log_info "Waiting for admin container to complete setup..."
    while [[ "${waited}" -lt 600 ]]; do
        local admin_status
        admin_status=$(docker inspect "${admin_name}" --format '{{.State.Status}}' 2>/dev/null || echo "running")
        if [[ "${admin_status}" = "exited" ]]; then
            admin_exit_code=$(docker inspect "${admin_name}" --format '{{.State.ExitCode}}' 2>/dev/null || echo "1")
            log_info "Admin container exited with code: ${admin_exit_code}"
            break
        fi
        if [[ $((waited % 30)) -eq 0 ]] && [[ "${waited}" -gt 0 ]]; then
            log_info "Still waiting for admin to complete... (${waited}s/600s)"
        fi
        sleep 2
        waited=$((waited + 2))
    done

    if [[ "${admin_exit_code}" != "0" ]]; then
        log_test_result "${test_name}" "FAIL" "Admin container failed with exit code: ${admin_exit_code}"
        docker logs "${admin_name}" --tail 50 2>&1 | tee -a "${LOG_FILE}" || true
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-k8s" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Give worker a moment to start after admin completes
    sleep 5

    # Check worker
    local worker_name="${PROJECT_NAME}-k8s-openemr-worker-1"
    # shellcheck disable=SC2310
    if ! wait_for_healthy "${worker_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Worker container did not become healthy"
        docker logs "${worker_name}" --tail 50 2>&1 | tee -a "${LOG_FILE}" || true
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-k8s" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Check that OpenEMR is configured
    local config_status
    config_status=$(check_openemr_configured "${worker_name}")

    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-k8s" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if [[ "${admin_exit_code}" = "0" ]] && [[ "${config_status}" = "1" ]]; then
        log_test_result "${test_name}" "PASS" "Kubernetes mode working correctly"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "Admin exit code: ${admin_exit_code}, Config status: ${config_status}"
        return 1
    fi
}

# Test 7: XDebug configuration
test_xdebug_configuration() {
    local test_name="XDebug Configuration"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/xdebug"
    mkdir -p "${test_dir}"

    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123
      XDEBUG_ON: 1
      XDEBUG_IDE_KEY: PHPSTORM
    ports:
      - "8086:80"
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    log_info "Starting containers..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-xdebug" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        cd - >/dev/null
        return 1
    fi

    local container_name="${PROJECT_NAME}-xdebug-openemr-1"

    # shellcheck disable=SC2310
    if ! wait_for_healthy "${container_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Container did not become healthy"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-xdebug" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Binary container doesn't support XDebug (static binaries don't support dynamic extensions)
    if [[ "${VERSION}" = "binary" ]]; then
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-xdebug" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        log_test_result "${test_name}" "SKIP" "XDebug not supported in binary container (static binaries)"
        return 0
    fi

    # Check if XDebug is configured
    local php_modules
    php_modules=$(docker exec "${container_name}" php -m 2>/dev/null || true)
    local xdebug_configured
    xdebug_configured=$(grep -q xdebug <<< "${php_modules}" && echo "1" || echo "0")

    # Check if opcache is disabled (XDebug and opcache are incompatible) - use correct php.ini path
    local php_ini_path
    if [[ "${VERSION}" = "binary" ]]; then
        php_ini_path="/usr/local/etc/php/php.ini"
    else
        local php_abbr
        php_abbr=$(docker exec "${container_name}" printenv PHP_VERSION_ABBR 2>/dev/null || echo "85")
        php_ini_path="/etc/php${php_abbr}/php.ini"
    fi
    local opcache_disabled
    opcache_disabled=$(docker exec "${container_name}" grep -q "opcache.enable=0" "${php_ini_path}" 2>/dev/null && echo "1" || echo "0")

    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-xdebug" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if [[ "${xdebug_configured}" = "1" ]] && [[ "${opcache_disabled}" = "1" ]]; then
        log_test_result "${test_name}" "PASS" "XDebug configured and opcache disabled"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "XDebug configured: ${xdebug_configured}, Opcache disabled: ${opcache_disabled}"
        return 1
    fi
}

# Test 8: Document upload/storage
test_document_upload() {
    local test_name="Document Upload/Storage"
    log_test_start "${test_name}"

    local test_dir="${TESTS_DIR}/document_upload"
    mkdir -p "${test_dir}"

    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123${flex_env_vars}
    ports:
      - "8087:80"
    volumes:
      - documents_data:/var/www/localhost/htdocs/openemr/sites/default/documents
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:
  documents_data:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    log_info "Starting containers..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-docs" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        cd - >/dev/null
        return 1
    fi

    local container_name="${PROJECT_NAME}-docs-openemr-1"

    # shellcheck disable=SC2310
    if ! wait_for_healthy "${container_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Container did not become healthy"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-docs" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Check that documents directory exists and is writable
    local docs_dir_exists
    docs_dir_exists=$(docker exec "${container_name}" test -d /var/www/localhost/htdocs/openemr/sites/default/documents && echo "1" || echo "0")

    # Try to create a test file in documents directory
    local can_write
    can_write=$(docker exec "${container_name}" touch /var/www/localhost/htdocs/openemr/sites/default/documents/test.txt 2>/dev/null && echo "1" || echo "0")

    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-docs" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    if [[ "${docs_dir_exists}" = "1" ]] && [[ "${can_write}" = "1" ]]; then
        log_test_result "${test_name}" "PASS" "Documents directory exists and is writable"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "Docs dir exists: ${docs_dir_exists}, Can write: ${can_write}"
        return 1
    fi
}

# Test 9: Docker upgrade process
test_docker_upgrade() {
    local test_name="Docker Upgrade Process"
    log_test_start "${test_name}"

    # Skip upgrade test for flex containers (they don't have upgrade scripts)
    local docker_context_abs
    docker_context_abs=$(get_docker_context_abs)
    if [[ "${docker_context_abs}" == *"/flex"* ]]; then
        log_test_result "${test_name}" "SKIP" "Flex containers do not have upgrade scripts"
        return 0
    fi

    local test_dir="${TESTS_DIR}/docker_upgrade"
    mkdir -p "${test_dir}"
    local flex_env_vars
    flex_env_vars=$(get_flex_env_vars)

    cat > "${test_dir}/docker-compose.yml" <<EOF

services:
  mysql:
    image: mariadb:11.4
    command:
      - mariadbd
      - --character-set-server=utf8mb4
    environment:
      MYSQL_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      start_period: 10s
      interval: 10s
      timeout: 5s
      retries: 3
    volumes:
      - mysql_data:/var/lib/mysql
    networks:
      - test-network

  openemr:
    image: ${IMAGE_TAG}
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      MYSQL_HOST: mysql
      MYSQL_ROOT_PASS: root
      MYSQL_USER: openemr
      MYSQL_PASS: openemr
      MYSQL_DATABASE: openemr
      OE_USER: admin
      OE_PASS: testpass123${flex_env_vars}
    ports:
      - "8088:80"
    volumes:
      - upgrade_sites:/var/www/localhost/htdocs/openemr/sites
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 10m
      start_interval: 10s
      interval: 1m
      timeout: 5s
    networks:
      - test-network

volumes:
  mysql_data:
  upgrade_sites:

networks:
  test-network:
    driver: bridge
EOF

    cd "${test_dir}"

    # Step 1: Start fresh installation and wait for it to complete
    log_info "Step 1: Starting fresh installation..."
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml up -d 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to start containers"
        return 1
    fi

    local container_name="${PROJECT_NAME}-upgrade-openemr-1"

    # Wait for container to be healthy and configured
    # shellcheck disable=SC2310
    if ! wait_for_healthy "${container_name}" 600; then
        log_test_result "${test_name}" "FAIL" "Container did not become healthy"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Wait for OpenEMR to be configured
    log_info "Waiting for OpenEMR to be configured..."
    local config_status="0"
    local waited=0
    while [[ "${waited}" -lt 300 ]] && [[ "${config_status}" != "1" ]]; do
        config_status=$(check_openemr_configured "${container_name}")
        if [[ "${config_status}" = "1" ]]; then
            log_info "OpenEMR is configured"
            break
        fi
        sleep 5
        waited=$((waited + 5))
    done

    if [[ "${config_status}" != "1" ]]; then
        log_test_result "${test_name}" "FAIL" "OpenEMR was not configured"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Step 2: Get current version from container and verify all version files exist
    local current_version
    current_version=$(docker exec "${container_name}" cat /root/docker-version 2>/dev/null || echo "0")
    log_info "Current container version (from /root/docker-version): ${current_version}"

    # Verify code version file exists (needed for upgrade check)
    local code_version_exists
    code_version_exists=$(docker exec "${container_name}" test -f /var/www/localhost/htdocs/openemr/docker-version && echo "1" || echo "0")
    if [[ "${code_version_exists}" = "0" ]]; then
        log_info "Creating code version file to match root version..."
        docker exec "${container_name}" sh -c "echo -n '${current_version}' > /var/www/localhost/htdocs/openemr/docker-version" 2>/dev/null || true
    fi

    local code_version
    code_version=$(docker exec "${container_name}" cat /var/www/localhost/htdocs/openemr/docker-version 2>/dev/null || echo "0")
    log_info "Code version (from /var/www/localhost/htdocs/openemr/docker-version): ${code_version}"

    # Step 3: Set an older version in sites/default/docker-version to trigger upgrade
    # Set it to version 1 (assuming current version is higher)
    log_info "Step 2: Setting older version marker to trigger upgrade..."
    docker exec "${container_name}" sh -c 'echo -n "1" > /var/www/localhost/htdocs/openemr/sites/default/docker-version' 2>/dev/null || true

    # Verify the old version was set
    local old_version
    old_version=$(docker exec "${container_name}" cat /var/www/localhost/htdocs/openemr/sites/default/docker-version 2>/dev/null || echo "0")
    log_info "Set sites version to: ${old_version}"

    if [[ "${old_version}" != "1" ]]; then
        log_test_result "${test_name}" "FAIL" "Failed to set old version marker"
        cd "${test_dir}"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Prepare code-version bind-mount used only for the recreate below.
    #
    # openemr.sh's check_upgrade guard requires /root/docker-version to equal
    # the code copy at ${OE_ROOT}/docker-version before it fires. In a normal
    # production image both come from the same build so they always match; in
    # a locally-built branch-cut PR image the /root/ copy is ahead (bumped by
    # the PR) while the code copy came from a fresh git clone of the target
    # branch that predates the PR merge. openemr.sh's setup writeback syncs
    # them in the writable layer during Step 1, but the recreate in Step 3
    # wipes the writable layer, so the code copy reverts to the git-cloned
    # value and the guard fails again — the recreate boot skips the upgrade
    # and the test asserts "Upgrade started: 0".
    #
    # The bind-mount pins the code-version file to the /root/ value across
    # the recreate. We can't apply it during Step 1 because with the pin in
    # place on a fresh install, the fresh-boot check_upgrade fires before
    # openemr is configured (root == code from the pin, sites still at the
    # git-cloned value → guard passes → run_upgrade → "Cannot upgrade -
    # OpenEMR is not configured yet" → unhealthy container). Passing the
    # override compose file only to the recreate's up command scopes the
    # bind-mount to Step 3 alone.
    log_info "Preparing code-version bind-mount for recreate..."
    echo -n "${current_version}" > "${test_dir}/code-version-override"
    # `start_period` extended in the recreate override to match the
    # wait_for_healthy budget below (20m). The base compose file's
    # 10m is right-sized for Step 1's fresh-install boot (Apache up in
    # seconds, no upgrade path), but the recreate boot runs the full
    # fsupgrade cascade + SQL upgrade + SSL/config setup before Apache
    # starts. Without this extension the healthcheck's default retries
    # (3 * 1m interval = 3m) would fire "unhealthy" ~13m after startup
    # (10m start_period + 3m retries), which wait_for_healthy treats as
    # an early-return failure -- so a wait_for_healthy timeout > 13m
    # would silently be capped at 13m by Docker's own unhealthy verdict.
    # 20m keeps the whole wait window within start_period, so failed
    # checks never accumulate to unhealthy during the upgrade. See G40.
    # Full healthcheck redeclared (rather than just the overridden
    # start_period key) to sidestep any compose-version differences in
    # partial-healthcheck merge behavior -- keys here must stay in sync
    # with the base docker-compose.yml openemr healthcheck EXCEPT
    # start_period (10m -> 20m for the upgrade cascade, per above).
    cat > "${test_dir}/docker-compose.recreate.yml" <<EOF

services:
  openemr:
    volumes:
      - ${test_dir}/code-version-override:/var/www/localhost/htdocs/openemr/docker-version:ro
    healthcheck:
      test: ["CMD", "curl", "-fsSLo", "/dev/null", "http://localhost/"]
      start_period: 20m
      start_interval: 2s
      interval: 1m
      timeout: 5s
      retries: 3
EOF
    log_info "Bind-mount override pinned to: ${current_version}"

    # Step 4: Recreate container to trigger upgrade check.
    # A real upgrade always ships as a new image -> new container; recreating
    # (rather than restarting) also restores setup-removed files such as
    # sql_upgrade.php from the image, which the fsupgrade scripts require.
    # Note: the sites/default/docker-version marker set above lives on the
    # upgrade_sites volume and survives recreation; the code-version fix-up
    # in Step 2 lives in the writable layer and does not (acceptable: images
    # missing the code version file cannot upgrade in production either).
    log_info "Step 3: Recreating container to trigger upgrade..."
    cd "${test_dir}"
    # shellcheck disable=SC2310  # Stop/rm may no-op if container already exited
    run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml stop openemr 2>&1 | tee -a "${LOG_FILE}" || true
    # shellcheck disable=SC2310  # rm may no-op if container was never created
    run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml rm -f openemr 2>&1 | tee -a "${LOG_FILE}" || true
    # shellcheck disable=SC2310  # Error handling is explicit via if/return
    if ! run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml -f docker-compose.recreate.yml up -d openemr 2>&1 | tee -a "${LOG_FILE}"; then
        log_test_result "${test_name}" "FAIL" "Failed to recreate container"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi
    cd - >/dev/null

    # Wait a moment for container to recreate
    sleep 5

    # Wait for container to be healthy again after recreate.
    #
    # Timeout deliberately higher than the sibling wait_for_healthy calls
    # in this file: this is the only path that runs the FULL upgrade
    # cascade. Step 2 above sets sites/default/docker-version=1
    # intentionally (worst-case starting point) so openemr.sh walks
    # every fsupgrade-N.sh from 2 up to /root/docker-version, processes
    # the SQL upgrade file, then sets up SSL/cert/config before Apache
    # starts. That's the point of this test -- catch accidental
    # regressions on ANY prior fsupgrade-N.sh script, not just the one
    # the PR added. Total pre-Apache time grows linearly with N because
    # each patch cycle adds one more fsupgrade-N.sh to walk (see G12 /
    # G34 / G40 for the surrounding history). Patch-prep PR
    # openemr/openemr#14072 (8.4.1 dev cycle on rel-840, adding
    # fsupgrade-15.sh) was the first observation that the classic 600s
    # window is now tight; total-time was 605s on the runner, missing
    # the health check by 5s even though the upgrade + Apache start
    # completed successfully. 1200s gives comfortable headroom for
    # future fsupgrade-N additions without hiding a real slowdown --
    # if the recreate ever exceeds 1200s that's a genuine regression
    # worth investigating.
    #
    # Paired with `start_period: 20m` in the recreate healthcheck
    # override written above. Both need to match: wait_for_healthy
    # returns immediately on Docker `unhealthy` verdict, which the
    # default healthcheck settings would produce ~13m after startup
    # if pre-Apache time exceeded start_period. Keeping start_period
    # >= wait_for_healthy's max_wait means Docker's verdict can only
    # be "starting" or "healthy" for the whole wait window.
    # shellcheck disable=SC2310
    if ! wait_for_healthy "${container_name}" 1200; then
        log_test_result "${test_name}" "FAIL" "Container did not become healthy after recreate"
        docker logs "${container_name}" --tail 50 2>&1 | tee -a "${LOG_FILE}" || true
        cd "${test_dir}"
        # shellcheck disable=SC2310  # Cleanup should not fail the test
        run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
        cd - >/dev/null
        return 1
    fi

    # Give upgrade time to complete if it's running
    sleep 10

    # Step 5: Check logs for upgrade messages (recreated container's logs)
    log_info "Step 4: Checking upgrade logs..."
    local all_logs
    all_logs=$(docker logs "${container_name}" 2>&1 || echo "")

    local upgrade_started
    upgrade_started=$(grep -q "Starting OpenEMR upgrade process\|Upgrade detected" <<< "${all_logs}" && echo "1" || echo "0")

    local upgrade_completed
    upgrade_completed=$(grep -q "OpenEMR upgrade completed successfully" <<< "${all_logs}" && echo "1" || echo "0")

    # Also check for upgrade script execution messages
    local upgrade_scripts_run
    upgrade_scripts_run=$(grep -q "Processing fsupgrade-.*\.sh upgrade script" <<< "${all_logs}" && echo "1" || echo "0")

    # Step 6: Verify version marker was updated
    log_info "Step 5: Verifying version marker was updated..."
    local new_version
    new_version=$(docker exec "${container_name}" cat /var/www/localhost/htdocs/openemr/sites/default/docker-version 2>/dev/null || echo "0")
    log_info "Version after upgrade: ${new_version} (was ${old_version}, should be ${current_version})"

    # Also verify the version files exist and match
    local root_version
    root_version=$(docker exec "${container_name}" cat /root/docker-version 2>/dev/null || echo "0")
    local code_version
    code_version=$(docker exec "${container_name}" cat /var/www/localhost/htdocs/openemr/docker-version 2>/dev/null || echo "0")
    log_info "Root version: ${root_version}, Code version: ${code_version}, Sites version: ${new_version}"

    # Step 7: Verify OpenEMR is still configured and accessible
    local config_after_upgrade
    config_after_upgrade=$(check_openemr_configured "${container_name}")

    local http_status
    http_status=$(curl -sL -o /dev/null -w "%{http_code}" "http://localhost:8088/interface/login/login.php" || echo "000")

    # Debug: Show relevant log lines if upgrade didn't run
    if [[ "${upgrade_started}" = "0" ]] || [[ "${upgrade_completed}" = "0" ]]; then
        log_info "Debug: Recent container logs:"
        docker logs "${container_name}" --tail 100 2>&1 | grep -i "upgrade\|version\|docker-version" | tail -20 | tee -a "${LOG_FILE}" || true
    fi

    cd "${test_dir}"
    # shellcheck disable=SC2310  # Cleanup should not fail the test
    run_docker_compose "${PROJECT_NAME}-upgrade" -f docker-compose.yml down --volumes >/dev/null 2>&1 || true
    cd - >/dev/null

    # Evaluate test results
    # Upgrade is successful if:
    # 1. Version was updated from old to current (even if logs aren't perfect)
    # 2. OR upgrade messages are found in logs
    # 3. AND OpenEMR is still configured and accessible
    local version_updated="0"
    if [[ "${new_version}" = "${current_version}" ]] && [[ "${new_version}" != "${old_version}" ]]; then
        version_updated="1"
    fi

    if [[ "${version_updated}" = "1" ]] && \
       [[ "${config_after_upgrade}" = "1" ]] && \
       [[ "${http_status}" = "200" ]]; then
        log_test_result "${test_name}" "PASS" "Upgrade completed successfully (${old_version} -> ${new_version})"
        return 0
    elif [[ "${upgrade_started}" = "1" ]] && \
         [[ "${upgrade_completed}" = "1" ]] && \
         [[ "${config_after_upgrade}" = "1" ]] && \
         [[ "${http_status}" = "200" ]]; then
        log_test_result "${test_name}" "PASS" "Upgrade completed successfully (logs confirmed)"
        return 0
    else
        log_test_result "${test_name}" "FAIL" "Upgrade started: ${upgrade_started}, Completed: ${upgrade_completed}, Scripts run: ${upgrade_scripts_run}, Version updated: ${version_updated} (${old_version} -> ${new_version}), Config: ${config_after_upgrade}, HTTP: ${http_status}"
        return 1
    fi
}

# ============================================================================
# MAIN EXECUTION
# ============================================================================

main() {
    # Parse command line arguments
    local test_filter="${TEST_FILTER:-}"
    while [[ $# -gt 0 ]]; do
        case $1 in
            --test)
                test_filter="${2:-}"
                shift 2
                ;;
            --verbose)
                VERBOSE="yes"
                shift
                ;;
            --keep-containers)
                KEEP_CONTAINERS="yes"
                shift
                ;;
            --version)
                VERSION="${2:-release}"
                DOCKERFILE_CONTEXT="../${VERSION}"
                IMAGE_TAG="openemr:${VERSION}-test"
                shift 2
                ;;
            *)
                log_error "Unknown option: $1"
                echo "Usage: $0 [--test TEST_NAME] [--verbose] [--keep-containers] [--version VERSION]"
                exit 1
                ;;
        esac
    done

    log_section "OpenEMR Container Functional Test Suite"

    # Clean up any leftover containers/volumes from previous test runs
    log_info "Cleaning up any leftover test containers and volumes..."
    # Note: We don't use run_docker_compose here because we're cleaning up at startup
    # and don't have test directories available yet
    for project in fresh manual ssl redis swarm swarm-takeover k8s xdebug docs upgrade; do
        # Unset DOCKER_CONTEXT (Docker CLI variable) to avoid conflicts
        # We don't restore it because we use DOCKERFILE_CONTEXT internally, not DOCKER_CONTEXT
        unset DOCKER_CONTEXT
        docker compose -p "${PROJECT_NAME}-${project}" down --remove-orphans --volumes >/dev/null 2>&1 || true
    done

    # Create results directory
    mkdir -p "${RESULTS_DIR}"

    # Initialize result file
    local result_date
    result_date=$(date)
    {
        echo "OpenEMR Container Functional Test Results - ${result_date}"
        echo "Test Suite Version: 1.0"
        echo "Docker Context: ${DOCKERFILE_CONTEXT}"
        echo "Image Tag: ${IMAGE_TAG}"
        echo "Version: ${VERSION}"
        echo ""
    } > "${RESULT_FILE}"

    # Pre-build the OpenEMR image once so all tests reuse it.
    # This avoids rebuilding from the Dockerfile in every test, which is both
    # slow (~5 min each) and triggers BuildKit cache corruption in CI.
    log_info "Pre-building OpenEMR image: ${IMAGE_TAG}..."
    local docker_context_abs
    docker_context_abs=$(get_docker_context_abs)
    if ! docker build -t "${IMAGE_TAG}" "${docker_context_abs}" 2>&1 | tee -a "${LOG_FILE}"; then
        log_error "Failed to build OpenEMR image"
        return 1
    fi
    log_success "Image ${IMAGE_TAG} built successfully"
    echo ""

    log_info "Starting test suite..."
    log_info "Results will be saved to: ${RESULT_FILE}"
    log_info "Logs will be saved to: ${LOG_FILE}"
    echo ""

    # Define all tests (using function name mapping for bash 3.2 compatibility)
    run_test() {
        local test_name="$1"
        local test_func="$2"

        if [[ -z "${test_filter:-}" ]] || [[ "${test_name}" = "${test_filter}" ]]; then
            ${test_func} || true
        else
            log_test_result "${test_name}" "SKIP" "Filtered out"
        fi
    }

    # Run all tests
    run_test "fresh_installation" "test_fresh_installation"
    run_test "manual_setup" "test_manual_setup"
    run_test "ssl_configuration" "test_ssl_configuration"
    run_test "redis_sessions" "test_redis_sessions"
    run_test "swarm_mode" "test_swarm_mode"
    run_test "swarm_takeover" "test_swarm_takeover"
    run_test "kubernetes_mode" "test_kubernetes_mode"
    run_test "xdebug_configuration" "test_xdebug_configuration"
    run_test "document_upload" "test_document_upload"
    run_test "docker_upgrade" "test_docker_upgrade"

    # Print summary
    log_section "Test Summary"
    echo "Tests Passed: ${TESTS_PASSED}" | tee -a "${LOG_FILE}"
    echo "Tests Failed: ${TESTS_FAILED}" | tee -a "${LOG_FILE}"
    echo "Tests Skipped: ${TESTS_SKIPPED}" | tee -a "${LOG_FILE}"
    echo "" | tee -a "${LOG_FILE}"

    {
        echo ""
        echo "=== Summary ==="
        echo "Tests Passed: ${TESTS_PASSED}"
        echo "Tests Failed: ${TESTS_FAILED}"
        echo "Tests Skipped: ${TESTS_SKIPPED}"
    } >> "${RESULT_FILE}"

    if [[ ${#FAILED_TESTS[@]} -gt 0 ]]; then
        log_error "Failed tests:"
        for test in "${FAILED_TESTS[@]}"; do
            echo "  - ${test}" | tee -a "${LOG_FILE}"
        done
        echo "" | tee -a "${LOG_FILE}"
    fi

    if [[ "${TESTS_FAILED}" -eq 0 ]]; then
        log_success "All tests passed!"
        echo "All tests passed!" >> "${RESULT_FILE}"
        return 0
    else
        log_error "Some tests failed. See ${RESULT_FILE} for details."
        return 1
    fi
}

# Run main function
main "$@"
