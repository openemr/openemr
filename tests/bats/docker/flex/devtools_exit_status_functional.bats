# BATS: flex devtools — exit status of the code-quality and test handlers
#
# Each test runs a copy of devtools whose library and webroot paths point
# into BATS_TEST_TMPDIR, with stub php, composer, npm and phpunit that log
# their arguments and fail when the arguments contain FAIL_ON.

load '../helpers'

setup() {
    SCRIPT_DIR="$(get_script_dir flex)"
    WEBROOT="${BATS_TEST_TMPDIR}/webroot"
    STUBS="${BATS_TEST_TMPDIR}/stubs"
    LOG="${BATS_TEST_TMPDIR}/calls.log"
    DEVTOOLS="${BATS_TEST_TMPDIR}/devtools"
    mkdir -p "${WEBROOT}/vendor/bin"

    # devtools sources the library at an absolute path. The handlers under
    # test need none of it; run_tool_as_apache passes through in case
    # run_at_openemr_root delegates to it.
    printf 'run_tool_as_apache() { "$@"; }\n' > "${BATS_TEST_TMPDIR}/devtoolsLibrary.source"
    sed -e "s#/root/devtoolsLibrary.source#${BATS_TEST_TMPDIR}/devtoolsLibrary.source#" \
        -e "s#/var/www/localhost/htdocs/openemr#${WEBROOT}#g" \
        "${SCRIPT_DIR}/utilities/devtools" > "${DEVTOOLS}"

    # The shebang matters: find -exec, unlike bash, cannot run a script
    # without one.
    local body
    body="#!/usr/bin/env bash
printf '%s %s\\n' \"\$(basename \"\$0\")\" \"\$*\" >> '${LOG}'
case \"\$*\" in *\"\${FAIL_ON:-<none>}\"*) exit 3 ;; esac
exit 0"
    create_stub_command "${STUBS}" php "${body}"
    create_stub_command "${STUBS}" composer "${body}"
    create_stub_command "${STUBS}" npm "${body}"
    create_stub_command "${WEBROOT}/vendor/bin" phpunit "${body}"
}

run_devtools() {
    run_with_stubbed_path "${STUBS}" bash "${DEVTOOLS}" "$@"
}

@test "flex devtools: a passing handler exits 0" {
    run_devtools unit-test
    [[ $status -eq 0 ]]
    grep -q -- '^phpunit --testsuite unit --testdox$' "${LOG}"
}

@test "flex devtools: a failing handler exits with the tool's status" {
    FAIL_ON='--testsuite unit' run_devtools unit-test
    [[ $status -eq 3 ]]
}

@test "flex devtools: a failing composer handler exits nonzero" {
    FAIL_ON='codespell' run_devtools codespell
    [[ $status -eq 3 ]]
}

@test "flex devtools: phpstan fails when diagnose fails and still runs analyze" {
    FAIL_ON='diagnose' run_devtools phpstan
    [[ $status -eq 1 ]]
    grep -q -- 'analyze$' "${LOG}"
}

@test "flex devtools: phpstan fails when analyze fails" {
    FAIL_ON='analyze' run_devtools phpstan
    [[ $status -eq 1 ]]
}

@test "flex devtools: phpstan exits 0 when diagnose and analyze pass" {
    run_devtools phpstan
    [[ $status -eq 0 ]]
    [[ $(wc -l < "${LOG}") -eq 2 ]]
}

@test "flex devtools: jut-reports-build fails without claiming the reports are ready" {
    FAIL_ON='test:js-coverage' run_devtools jut-reports-build
    [[ $status -eq 3 ]]
    [[ $output != *"Done, you can view reports"* ]]
}

@test "flex devtools: jut-reports-build exits 0 when the reports build" {
    run_devtools jut-reports-build
    [[ $status -eq 0 ]]
    [[ $output == *"Done, you can view reports"* ]]
}

@test "flex devtools: clean-sweep-tests keeps going after a failure and exits nonzero" {
    FAIL_ON='--testsuite unit' run_devtools clean-sweep-tests
    [[ $status -eq 1 ]]
    # phpunit-isolated is the last step; it still ran.
    [[ $(tail -n 1 "${LOG}") == 'composer phpunit-isolated' ]]
}

@test "flex devtools: clean-sweep-tests exits 0 when every step passes" {
    run_devtools clean-sweep-tests
    [[ $status -eq 0 ]]
}

@test "flex devtools: clean-sweep keeps going after a failure and exits nonzero" {
    FAIL_ON='phpcbf' run_devtools clean-sweep
    [[ $status -eq 1 ]]
    [[ $(tail -n 1 "${LOG}") == 'composer phpunit-isolated' ]]
}

@test "flex devtools: an unmatched name still falls through and exits 0" {
    run_devtools no-such-command
    [[ $status -eq 0 ]]
    [[ ! -e "${LOG}" ]]
}

@test "flex devtools: php-parserror exits 0 when php reports nothing" {
    # The stub php prints nothing, so no file reports an error.
    printf '<?php\n' > "${WEBROOT}/ok.php"
    run_devtools php-parserror
    [[ $status -eq 0 ]]
    grep -q -- 'php -d error_reporting=32767 -l ./ok.php' "${LOG}"
}

@test "flex devtools: php-parserror fails when php reports an error" {
    printf '<?php\n' > "${WEBROOT}/bad.php"
    create_stub_command "${STUBS}" php '#!/usr/bin/env bash
echo "PHP Parse error: in $4" >&2'
    run_devtools php-parserror
    [[ $status -eq 1 ]]
    [[ $output == *"PHP Parse error: in ./bad.php"* ]]
}

@test "flex devtools: php-parserror skips rector fixtures" {
    printf 'not php\n-----\nnot php\n' > "${WEBROOT}/rule.php.inc"
    printf '<?php\n' > "${WEBROOT}/legacy.inc"
    run_devtools php-parserror
    [[ $status -eq 0 ]]
    grep -q -- 'legacy.inc' "${LOG}"
    ! grep -q -- 'rule.php.inc' "${LOG}"
}
