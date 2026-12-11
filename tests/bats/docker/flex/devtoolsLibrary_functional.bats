# BATS: flex devtoolsLibrary.source — functional tests (source and call prepareVariables)

load '../helpers'

setup() {
    SCRIPT_DIR="$(get_script_dir flex)"
    LIB="${SCRIPT_DIR}/utilities/devtoolsLibrary.source"
    SCRIPT="${SCRIPT_DIR}/openemr.sh"
    [[ -f "$LIB" ]]
    [[ -f "$SCRIPT" ]]
}

@test "flex devtoolsLibrary: timing helpers use EPOCHREALTIME microseconds" {
    run bash -c "source '$LIB'; grep -Fq '\${EPOCHREALTIME/[.,]/}' '$LIB'"
    [[ $status -eq 0 ]]
    run bash -c "source '$LIB'; current_time_us"
    [[ $status -eq 0 ]] || return 1
    [[ "$output" =~ ^[0-9]+$ ]] || return 1
    run bash -c "source '$LIB'; elapsed_time_us 1000000 1234567"
    [[ $status -eq 0 ]] || return 1
    [[ "$output" == "234567" ]] || return 1
    run bash -c "source '$LIB'; elapsed_time_us 1234567 1000000"
    [[ $status -eq 0 ]] || return 1
    [[ "$output" == "0" ]] || return 1
    run bash -c "source '$LIB'; format_elapsed_seconds 4999"
    [[ $status -eq 0 ]] || return 1
    [[ "$output" == "0.00" ]] || return 1
    run bash -c "source '$LIB'; format_elapsed_seconds 5000"
    [[ $status -eq 0 ]] || return 1
    [[ "$output" == "0.01" ]] || return 1
    run bash -c "source '$LIB'; format_elapsed_seconds 234567"
    [[ $status -eq 0 ]] || return 1
    [[ "$output" == "0.23" ]] || return 1
}

@test "flex openemr.sh: startup timing avoids busybox nanoseconds and python" {
    run grep -q 'date +%s\.%N' "$SCRIPT"
    [[ $status -ne 0 ]] || return 1
    run grep -q 'python3 -c "print(round' "$SCRIPT"
    [[ $status -ne 0 ]] || return 1
    run grep -Fq 'PERM_DURATION_US >= 5000' "$SCRIPT"
    [[ $status -eq 0 ]] || return 1
}

@test "flex devtoolsLibrary: prepareVariables with custom env sets CONFIGURATION" {
    run bash -c "export MYSQL_HOST=db.example.com MYSQL_ROOT_PASS=secret123 MYSQL_USER=oeuser MYSQL_PASS=oepass MYSQL_DATABASE=oedb MYSQL_PORT=3307 OE_USER=admin OE_PASS=adminpass; source '$LIB'; prepareVariables; echo \"CONFIG=\$CONFIGURATION\""
    [[ $status -eq 0 ]]
    [[ $output == *"server=db.example.com"* ]]
    [[ $output == *"rootpass=secret123"* ]]
    [[ $output == *"login=oeuser"* ]]
    [[ $output == *"dbname=oedb"* ]]
}

@test "flex devtoolsLibrary: prepareVariables sets CUSTOM_* variables" {
    run bash -c "export MYSQL_HOST=localhost MYSQL_ROOT_PASS=root MYSQL_USER=customuser MYSQL_PASS=custompass MYSQL_DATABASE=customdb; source '$LIB'; prepareVariables; echo \"CUSER=\$CUSTOM_USER CDB=\$CUSTOM_DATABASE\""
    [[ $status -eq 0 ]]
    [[ $output == *"CUSER=customuser"* ]]
    [[ $output == *"CDB=customdb"* ]]
}

@test "flex devtoolsLibrary: prepareVariables defaults (openemr, 3306)" {
    run bash -c "export MYSQL_ROOT_PASS=root; source '$LIB'; prepareVariables; echo \"CUSER=\$CUSTOM_USER CPORT=\$CUSTOM_PORT\""
    [[ $status -eq 0 ]]
    [[ $output == *"CUSER=openemr"* ]]
    [[ $output == *"CPORT=3306"* ]]
}

@test "flex devtoolsLibrary: run_tool_as_apache runs the tool as apache with a writable HOME" {
    # su-exec resets HOME to apache's passwd home (/var/www, root-owned), so
    # the helper prepares DEVTOOLS_APACHE_HOME and passes it through env.
    # Each argument must reach the tool verbatim.
    local stub_dir="${BATS_TEST_TMPDIR}/stubs"
    local log="${BATS_TEST_TMPDIR}/calls.log"
    create_stub_command "$stub_dir" mkdir "printf 'mkdir %s\n' \"\$*\" >> '$log'"
    create_stub_command "$stub_dir" chown "printf 'chown %s\n' \"\$*\" >> '$log'"
    create_stub_command "$stub_dir" su-exec "printf 'su-exec' >> '$log'; printf ' <%s>' \"\$@\" >> '$log'; printf '\n' >> '$log'"
    run_with_stubbed_path "$stub_dir" bash -c "source '$LIB'; DEVTOOLS_SHARED_CACHES=''; run_tool_as_apache composer phpcs -- --standard='PSR12 \$x' 'a b'"
    [[ $status -eq 0 ]]
    run cat "$log"
    [[ ${lines[0]} == "mkdir -p /var/cache/devtools-apache-home" ]]
    [[ ${lines[1]} == "chown apache:apache /var/cache/devtools-apache-home" ]]
    [[ ${lines[2]} == 'su-exec <apache> <env> <HOME=/var/cache/devtools-apache-home> <composer> <phpcs> <--> <--standard=PSR12 $x> <a b>' ]]
}

@test "flex devtoolsLibrary: run_tool_as_apache does not run the tool when the home cannot be prepared" {
    local stub_dir="${BATS_TEST_TMPDIR}/stubs"
    local log="${BATS_TEST_TMPDIR}/calls.log"
    create_stub_command "$stub_dir" mkdir 'exit 0'
    create_stub_command "$stub_dir" chown 'exit 1'
    create_stub_command "$stub_dir" su-exec "echo su-exec >> '$log'"
    run_with_stubbed_path "$stub_dir" bash -c "source '$LIB'; DEVTOOLS_SHARED_CACHES=''; run_tool_as_apache composer phpstan"
    [[ $status -eq 1 ]]
    [[ ! -e "$log" ]]
}

@test "flex devtoolsLibrary: run_tool_as_apache hands root-owned shared caches back to apache" {
    # The commit hooks run as root and can leave root-owned files in the
    # phpstan/rector caches; only caches holding such a file get chowned,
    # and a missing cache is skipped.
    local stub_dir="${BATS_TEST_TMPDIR}/stubs"
    local log="${BATS_TEST_TMPDIR}/calls.log"
    local dirty="${BATS_TEST_TMPDIR}/dirty" clean="${BATS_TEST_TMPDIR}/clean"
    mkdir -p "$dirty" "$clean"
    create_stub_command "$stub_dir" mkdir 'exit 0'
    create_stub_command "$stub_dir" find "[ \"\$1\" = '$dirty' ] && echo '$dirty/resultCache.php'; exit 0"
    create_stub_command "$stub_dir" chown "printf 'chown %s\n' \"\$*\" >> '$log'"
    create_stub_command "$stub_dir" su-exec "echo su-exec >> '$log'"
    run_with_stubbed_path "$stub_dir" bash -c "source '$LIB'; DEVTOOLS_SHARED_CACHES='$dirty $clean ${BATS_TEST_TMPDIR}/missing'; run_tool_as_apache composer rector-check"
    [[ $status -eq 0 ]]
    run cat "$log"
    [[ ${#lines[@]} -eq 3 ]]
    [[ ${lines[0]} == "chown apache:apache /var/cache/devtools-apache-home" ]]
    [[ ${lines[1]} == "chown -R apache:apache $dirty" ]]
    [[ ${lines[2]} == "su-exec" ]]
}

@test "flex devtoolsLibrary: run_tool_as_apache does not run the tool when a shared cache cannot be repaired" {
    local stub_dir="${BATS_TEST_TMPDIR}/stubs"
    local log="${BATS_TEST_TMPDIR}/calls.log"
    local dirty="${BATS_TEST_TMPDIR}/dirty"
    mkdir -p "$dirty"
    create_stub_command "$stub_dir" mkdir 'exit 0'
    create_stub_command "$stub_dir" find "echo '$dirty/resultCache.php'"
    create_stub_command "$stub_dir" chown '[ "$1" = "-R" ] && exit 1; exit 0'
    create_stub_command "$stub_dir" su-exec "echo su-exec >> '$log'"
    run_with_stubbed_path "$stub_dir" bash -c "source '$LIB'; DEVTOOLS_SHARED_CACHES='$dirty'; run_tool_as_apache composer phpstan"
    [[ $status -eq 1 ]]
    [[ ! -e "$log" ]]
}

@test "flex devtoolsLibrary: run_tool_as_apache does not run the tool when a shared cache scan fails" {
    # A failed find is not proof the cache is clean.
    local stub_dir="${BATS_TEST_TMPDIR}/stubs"
    local log="${BATS_TEST_TMPDIR}/calls.log"
    local cache="${BATS_TEST_TMPDIR}/cache"
    mkdir -p "$cache"
    create_stub_command "$stub_dir" mkdir 'exit 0'
    create_stub_command "$stub_dir" find 'exit 1'
    create_stub_command "$stub_dir" chown "printf 'chown %s\n' \"\$*\" >> '$log'"
    create_stub_command "$stub_dir" su-exec "echo su-exec >> '$log'"
    run_with_stubbed_path "$stub_dir" bash -c "source '$LIB'; DEVTOOLS_SHARED_CACHES='$cache'; run_tool_as_apache composer rector-check"
    [[ $status -eq 1 ]]
    run cat "$log"
    [[ ${#lines[@]} -eq 1 ]]
    [[ ${lines[0]} == "chown apache:apache /var/cache/devtools-apache-home" ]]
}
