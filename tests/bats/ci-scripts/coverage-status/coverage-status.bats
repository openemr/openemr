#!/usr/bin/env bats
#
# BATS tests for .github/scripts/coverage-status.sh.

load 'helpers'

setup() { setup_test_dir; }
teardown() { teardown_test_dir; }

@test "a coverage workflow is running -> pending" {
    runs a 1 'Isolated Tests' completed 2 'Test All Configurations' in_progress
    run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ ${status} -eq 0 ]]
    [[ $(statuses) = 'a context=ci/coverage-tests state=pending' ]]
    [[ ! -e ${MOCK_DIR}/curl.log ]]
}

@test "a queued coverage workflow counts as running" {
    runs a 1 'Integration tests' queued
    run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ $(statuses) = *'state=pending' ]]
}

@test "only other workflows are running -> success" {
    runs a 1 'Isolated Tests' completed 2 'All Checks Passed' in_progress
    uploads 1 merged processed
    run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ ${status} -eq 0 ]]
    [[ $(statuses) = 'a context=ci/coverage-tests state=success' ]]
}

@test "the run that just finished counts as finished, whatever the list says" {
    runs a 7 'Test All Configurations' in_progress
    uploads 1 merged
    COMPLETED_RUN_ID=7 run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ $(statuses) = *'state=success' ]]
}

@test "waits for Codecov to process the last uploads" {
    runs a 1 'Isolated Tests' completed
    uploads 1 merged started
    uploads 2 merged merged
    run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ $(wc -l < "${MOCK_DIR}/curl.log") -eq 2 ]]
    [[ $(statuses) = *'state=success' ]]
}

@test "an upload Codecov lost doesn't hold the status forever" {
    runs a 1 'Isolated Tests' completed
    uploads 1 started
    uploads 2 started
    uploads 3 started
    run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ ${status} -eq 0 ]]
    [[ $(wc -l < "${MOCK_DIR}/curl.log") -eq 3 ]]
    [[ $(statuses) = *'state=success' ]]
}

@test "Codecov can't be reached -> success anyway" {
    runs a 1 'Isolated Tests' completed
    run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ ${status} -eq 0 ]]
    [[ $(statuses) = *'state=success' ]]
}

@test "GitHub's runs can't be read -> fails without setting a status" {
    run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ ${status} -ne 0 ]]
    [[ -z $(statuses) ]]
}

@test "sweep releases only finished commits that are still pending" {
    pulls a PENDING b PENDING c SUCCESS d none
    runs a 1 'Isolated Tests' completed
    runs b 2 'Isolated Tests' in_progress
    run bash "${COVERAGE_STATUS_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ $(statuses) = 'a context=ci/coverage-tests state=success' ]]
}

@test "sweep goes on after a commit it can't read, then exits 1" {
    pulls a PENDING b PENDING
    runs b 1 'Isolated Tests' completed
    run bash "${COVERAGE_STATUS_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ $(statuses) = 'b context=ci/coverage-tests state=success' ]]
}

@test "a status that can't be written fails the run" {
    runs a 1 'Isolated Tests' in_progress
    MOCK_STATUS_EXIT=1 run bash "${COVERAGE_STATUS_SCRIPT}" a
    [[ ${status} -ne 0 ]]
}

@test "the script and the workflow list the same workflows" {
    in_script=$(sed -n "/^readonly WORKFLOWS='/,/^]'/p" "${COVERAGE_STATUS_SCRIPT}" | sed -n 's/^ *"\(.*\)",*$/\1/p')
    in_workflow=$(sed -n '/^    workflows:/,/^  [^ ]/p' "${COVERAGE_STATUS_WORKFLOW}" | sed -n 's/^    - //p')
    [[ -n ${in_script} ]]
    [[ ${in_script} = "${in_workflow}" ]]
}
