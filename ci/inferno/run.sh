#!/usr/bin/env bash

set -xeuo pipefail

clone_files() {
    echo 'Cloning files'
    git submodule update --init --recursive
    # We need to copy the contents of the files directory from the private
    # submodule in inferno-files into the `onc-certification-g10-test-kit` directory.
    # If the inferno-files directory is empty at this point, the user probably
    # does not have access to the inferno-files repository. In that case
    # print a warning that the process may take several hours and continue.

    INFERNO_FILES_DIR="inferno-files/files"
    TARGET_DIR="onc-certification-g10-test-kit"

    if [[ -d "${INFERNO_FILES_DIR}" ]] && ls -A "${INFERNO_FILES_DIR}" 2>/dev/null; then
        echo "Copying files from ${INFERNO_FILES_DIR} to ${TARGET_DIR}..."
        cp -r "${INFERNO_FILES_DIR}/"* "${TARGET_DIR}/"
        return 0
    fi

    echo "WARNING: ${INFERNO_FILES_DIR} directory is empty or missing."
    echo 'You may not have access to the private repository.'
    echo 'The process may take several hours to download all required terminology files.'
    return 1
}

initialize_terminology() {
    echo 'Initializing Terminology'
    time docker compose run --rm terminology_builder
    echo 'Terminology initialized'
}

check_inferno() {
    echo 'Checking Inferno terminology'
    # The output of the below command contains lines that look like this:
    # http://hl7.org/fhir/ValueSet/mimetypes: Expected codes: 2578 Actual codes: 2629
    # urn:ietf:bcp:13: Expected codes: 2578 Actual codes: 2629
    # As long as the count of Actual codes is greater than or equal to the count of Expected codes, we are good.

    local output
    output=$(docker compose run --rm inferno bundle exec rake terminology:check_built_terminology) || return

    local is_healthy=1

    while IFS= read -r line; do
        [[ "${line}" =~ .*Expected\ codes:\ ([0-9]+)\ Actual\ codes:\ ([0-9]+).* ]] || continue
        expected="${BASH_REMATCH[1]}"
        actual="${BASH_REMATCH[2]}"
        (( actual >= expected )) && continue
        echo "ISSUE: ${line} (Actual codes less than Expected)"
        is_healthy=0
    done <<< "${output}"

    if (( ! is_healthy )); then
        echo 'ERROR: Terminology check failed - some Actual codes are insufficient'
        return 1
    fi
    echo 'SUCCESS: Terminology check passed'
}

initialize_inferno() {
    echo 'Initializing Inferno'
    time docker compose run --rm inferno bundle exec inferno migrate
    echo 'Inferno lit'
}

##
# The snapshot restore (devtools resetOpenemr) deletes sites/* and copies a
# clean tree back from /openemr/sites. The flex image creates that copy only
# in its easy and insane dev modes, which this compose file uses neither of,
# so give it the committed sites tree. Without it the reinstall finds no
# sites/default and the installer refuses to create one (#16673).
stage_pristine_sites() {
    local repo_root=$1
    git -C "${repo_root}" archive HEAD sites |
        docker compose exec -T openemr sh -c 'rm -rf /openemr && mkdir /openemr && tar -x -f - -C /openemr'
    docker compose exec -T openemr test -f /openemr/sites/default/sqlconf.php
}

initialize_openemr() {
    echo 'Initializing OpenEMR'
    local -x DOCKER_DIR=inferno
    local -x OPENEMR_DIR=/var/www/localhost/htdocs/openemr
    local repo_root
    repo_root="$(git rev-parse --show-toplevel)"
    cd -P "${repo_root}"
    # shellcheck source-path=../..
    . ci/ciLibrary.source
    composer_install
    npm_build
    cd -
    dockers_env_start
    install_configure
    stage_pristine_sites "${repo_root}"
    "${HOME}/bin/openemr-cmd" pc inferno-files/files/resources/openemr-snapshots/2026-10-16-inferno-baseline.tgz
    "${HOME}/bin/openemr-cmd" rs 2026-10-16-inferno-baseline
    # Snapshot is from 8.5.0-dev (database 550). Upgrading from 8.4.1 re-runs
    # 8_4_1-to-8_5_0_upgrade.sql, which picks up schema added since then.
    docker compose exec -T openemr su-exec apache php "${OPENEMR_DIR}/sql_upgrade.php" --from=8.4.1
    # (may need to configure api globals here)
    # Prevent password expiration from blocking OAuth password grant
    docker compose exec -T openemr mariadb -u openemr --password=openemr -h mysql openemr \
        -e "UPDATE users_secure SET last_update_password = NOW()"

    # Configure coverage after containers are running and OpenEMR is initialized
    if [[ ${ENABLE_COVERAGE:-false} = true ]]; then
        # Set COMPOSE_FILE so docker compose commands work from any directory
        local compose_file="${repo_root}/ci/inferno/compose.yml"
        export COMPOSE_FILE="${compose_file}"

        cd -P "${repo_root}"
        configure_coverage
        setup_e2e_bookends apache
        # Stay in repo root - we have write permissions here
        echo "COVERAGE_RAW_TMPDIR=${RUNNER_TEMP:-/tmp}/coverage-inferno-raw"
    fi

    echo 'OpenEMR initialized'
}
run_testsuite() {
    local -x DOCKER_DIR=inferno
    local -x OPENEMR_DIR=/var/www/localhost/htdocs/openemr
    local repo_root
    repo_root="$(git rev-parse --show-toplevel)"

    # Set COMPOSE_FILE so docker compose commands work from any directory
    local compose_file="${repo_root}/ci/inferno/compose.yml"
    export COMPOSE_FILE="${compose_file}"

    cd -P "${repo_root}"
    # shellcheck source-path=../..
    . ci/ciLibrary.source
    # Stay in repo root - we have write permissions here and COMPOSE_FILE is set

    # Run PHPUnit tests with coverage if enabled. main() calls this function
    # as a condition, which turns off set -e inside it, so a failing phpunit
    # wouldn't stop it; keep phpunit's exit status and return it.
    local -a coverage_args=()
    if [[ ${ENABLE_COVERAGE:-false} = true ]]; then
        coverage_args=( --coverage-clover coverage.inferno-phpunit.clover.xml )
    fi
    local status=0
    # shellcheck disable=SC2310  # the status is kept and returned below
    phpunit --testsuite certification \
            "${coverage_args[@]}" \
            --log-junit junit-inferno.xml \
            -c "${OPENEMR_DIR}/phpunit.xml" || status=$?

    echo "Certification Tests Executed (exit code ${status})"
    return "${status}"
}

collect_inferno_coverage() {
    local -x DOCKER_DIR=inferno
    local -x OPENEMR_DIR=/var/www/localhost/htdocs/openemr
    local repo_root
    repo_root="$(git rev-parse --show-toplevel)"

    # Set COMPOSE_FILE so docker compose commands work from any directory
    local compose_file="${repo_root}/ci/inferno/compose.yml"
    export COMPOSE_FILE="${compose_file}"

    cd -P "${repo_root}"
    # shellcheck source-path=../..
    . ci/ciLibrary.source
    # Stay in repo root - we have write permissions here and COMPOSE_FILE is set

    echo 'Collecting Inferno coverage...'

    # Convert HTTP request coverage to clover.xml format
    # Run inside the container so file paths resolve correctly
    convert_coverage /tmp/openemr-coverage/inferno \
                     /dev/null \
                     --clover=coverage.inferno-http.clover.xml
    ls -lah coverage.inferno-http.clover.xml || true

    # Note: Individual coverage files (coverage.inferno-phpunit.clover.xml and
    # coverage.inferno-http.clover.xml) are uploaded separately to Codecov,
    # which handles server-side merging. No local merge needed.

    echo 'Inferno coverage collection completed'
}

main() {
    # Compose Bake will either be ignored or it will make builds faster.
    export COMPOSE_BAKE=1
    # BuildKit accepts platform arguments.
    # The classic Docker builder does not.
    # We need platform arguments.
    export DOCKER_BUILDKIT=1
    # Source the CI library for with_retry. run.sh runs from ci/inferno, so
    # resolve the repo root to find it.
    local repo_root
    repo_root="$(git rev-parse --show-toplevel)"
    # shellcheck source-path=SCRIPTDIR/..
    . "${repo_root}/ci/ciLibrary.source"
    local use_cloned_files
    # shellcheck disable=SC2310
    if clone_files; then
      use_cloned_files=1
    else
      use_cloned_files=0
    fi
    echo 'Pulling Docker images...'
    # Retry transient registry timeouts (issue #12423). --ignore-buildable
    # skips locally built services (inferno, worker, terminology_builder),
    # which the build step below handles.
    # shellcheck disable=SC2310  # with_retry's own exit status drives the error path here
    if ! with_registry_fallback docker compose pull --ignore-buildable; then
        echo 'ERROR: Failed to pull Docker images'
        exit 1
    fi
    echo 'Building Docker images...'
    if ! docker compose build; then
        echo 'ERROR: Failed to build Docker images'
        exit 1
    fi
    if (( ! use_cloned_files )); then
      initialize_terminology
      # A second build is needed after the terminology initialization
      echo 'Rebuilding Docker images after terminology initialization...'
      if ! docker compose build; then
          echo 'ERROR: Failed to rebuild Docker images'
          exit 1
      fi
    fi

    initialize_inferno
    check_inferno
    initialize_openemr

    # Run the test suite and capture exit code. (After "if ! run_testsuite",
    # $? is the negated status, 0, so capture it with || instead.)
    local exit_code=0
    # shellcheck disable=SC2310  # run_testsuite returns phpunit's status itself
    run_testsuite || exit_code=$?
    if (( exit_code != 0 )); then
        echo "FAILURE: Inferno certification tests failed with exit code: ${exit_code}"
        # Still try to collect coverage even on failure
        if [[ ${ENABLE_COVERAGE:-false} = true ]]; then
            # shellcheck disable=SC2310  # best effort; the test failure decides the exit code
            collect_inferno_coverage || echo "Warning: Coverage collection failed"
        fi
        exit "${exit_code}"
    fi

    # Collect coverage if enabled
    if [[ ${ENABLE_COVERAGE:-false} = true ]]; then
        collect_inferno_coverage
    fi

    echo 'SUCCESS: All Inferno certification tests completed successfully!'
}

main "$@"
