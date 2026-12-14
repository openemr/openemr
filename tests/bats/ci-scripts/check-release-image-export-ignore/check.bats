# BATS tests for .github/scripts/check-release-image-export-ignore.sh.
#
# The source repo is a real git repo (helpers.bash), so the archived and
# export-ignored lists come from real `git archive` at the commit the image
# records. The image is a fixture directory the docker mock serves as the
# web root, so the script's in-container probe runs unchanged.

load 'helpers'

setup() {
    setup_test_dir
}

teardown() {
    teardown_test_dir
}

# Put a file into the image fixture.
image_add() {
    mkdir -p "$(dirname "${MOCK_IMAGE_ROOT}/$1")"
    echo x > "${MOCK_IMAGE_ROOT}/$1"
}

# --- passing image ---

@test "image with exactly the archived tree passes" {
    standard_fixture
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"✓ openemr/openemr:check carries all "*" archived files of ${MOCK_SOURCE_COMMIT} and none of its "*" export-ignored files or "*" export-ignored directories"* ]]
    [[ "${output}" != *"::error::"* ]]
}

@test "non-ASCII and symlinked shipped files are not reported" {
    standard_fixture
    [[ -e "${MOCK_IMAGE_ROOT}/docs/café.txt" ]]
    [[ -L "${MOCK_IMAGE_ROOT}/docs/version-link.php" ]]
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

@test "docker/production stays shipped while docker/release is a stripped directory" {
    standard_fixture
    [[ -e "${MOCK_IMAGE_ROOT}/docker/production/docker-compose.yml" ]]
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    mkdir -p "${MOCK_IMAGE_ROOT}/docker/release"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *$'\n  docker/release\n'* || "${output}" == *$'\n  docker/release' ]]
}

# --- leaks ---

@test "a shipped tests/ file fails and both it and tests/ are listed" {
    standard_fixture
    image_add tests/Unit/FooTest.php
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:check ships 2 path(s) that .gitattributes marks export-ignore at ${MOCK_SOURCE_COMMIT}"* ]]
    [[ "${output}" == *"  tests/Unit/FooTest.php"* ]]
    [[ "${output}" == *$'\n  tests\n'* ]]
    [[ "${output}" != *"✓"* ]]
}

@test "a generated file in a stripped directory is caught though git never tracked it" {
    standard_fixture
    image_add tests/ONLY_GENERATED.php
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"ships 1 path(s)"* ]]
    [[ "${output}" == *"  tests"* ]]
}

@test "an empty stripped directory is caught" {
    standard_fixture
    mkdir -p "${MOCK_IMAGE_ROOT}/ci"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  ci"* ]]
}

@test "only the top-most stripped directory is probed" {
    standard_fixture
    mkdir -p "${MOCK_IMAGE_ROOT}/tests"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"ships 1 path(s)"* ]]
    [[ "${output}" != *"  tests/Unit"* ]]
}

@test "each export-ignored path is caught when shipped" {
    for path in phpunit.xml tools/release/x.php ci/run.sh .github/workflows/a.yml .gitattributes tests/bootstrap.php; do
        standard_fixture
        image_add "${path}"
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "not caught: ${path}"; return 1; }
        [[ "${output}" == *"  ${path}"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "a new export-ignore rule is covered without changing the script" {
    export IMAGE=openemr/openemr:check
    write_version 8.7.0
    make_source_repo 'newdev/ export-ignore'
    add_source_file newdev/tool.php
    make_image_root
    write_dockerfile 'FROM production AS test'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    image_add newdev/tool.php
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  newdev/tool.php"* ]]
    [[ "${output}" == *"  newdev"* ]]
}

@test "a shipped symlink at an export-ignored path is caught" {
    standard_fixture
    ln -s version.php "${MOCK_IMAGE_ROOT}/phpunit.xml"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  phpunit.xml"* ]]
}

@test "more than 50 leaks are truncated with a count" {
    standard_fixture
    local i
    for i in $(seq 1 60); do add_source_file "tests/Gen/T${i}.php"; done
    make_image_root
    for i in $(seq 1 60); do image_add "tests/Gen/T${i}.php"; done
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"ships 61 path(s)"* ]]
    [[ "${output}" == *"... and 11 more"* ]]
}

# --- the shipped tree must be complete ---

@test "a missing archived file fails" {
    for path in version.php src/Foo.php interface/main.php library/lib.php sql/database.sql docs/café.txt docker/production/docker-compose.yml; do
        standard_fixture
        rm -f "${MOCK_IMAGE_ROOT:?}/${path}"
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "not caught: ${path}"; return 1; }
        [[ "${output}" == *"::error::openemr/openemr:check is missing 1 path(s) that the release tarball of ${MOCK_SOURCE_COMMIT} carries"* ]]
        [[ "${output}" == *"  ${path}"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "a missing build output fails" {
    for path in vendor/autoload.php public; do
        standard_fixture
        rm -rf "${MOCK_IMAGE_ROOT:?}/${path}"
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "not caught: ${path}"; return 1; }
        [[ "${output}" == *"  ${path}"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "an empty image fails instead of passing vacuously" {
    standard_fixture
    rm -rf "${MOCK_IMAGE_ROOT:?}"/* "${MOCK_IMAGE_ROOT:?}"/.[!.]*
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"is missing"* ]]
    [[ "${output}" == *"  version.php"* ]]
}

@test "a missing web root fails instead of passing vacuously" {
    standard_fixture
    export MOCK_IMAGE_ROOT="${CWD}/no-such-root"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -ne 0 ]]
    [[ "${output}" != *"✓"* ]]
}

# --- the recorded source commit ---

@test "the check uses the commit the image records, not the branch tip" {
    standard_fixture
    add_source_file later/dev.php
    printf '%s\n' 'later/ export-ignore' >> "${SOURCE_REPO}/.gitattributes"
    git -C "${SOURCE_REPO}" commit --quiet -am 'ignore later'
    # The image was built before those commits; it has no later/ at all,
    # and nothing at the recorded commit says later/ is export-ignored.
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"of ${MOCK_SOURCE_COMMIT}"* ]]
}

@test "an image built from an older commit is not failed by a newer ignore rule" {
    standard_fixture
    image_add README.md
    add_source_file README.md
    make_image_root
    image_commit="${MOCK_SOURCE_COMMIT}"
    printf '%s\n' 'README.md export-ignore' >> "${SOURCE_REPO}/.gitattributes"
    git -C "${SOURCE_REPO}" commit --quiet -am 'ignore README'
    export MOCK_SOURCE_COMMIT="${image_commit}"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

@test "an image that records no source commit fails" {
    standard_fixture
    export MOCK_SOURCE_COMMIT=ABSENT
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"has no /root/openemr-source-commit"* ]]
}

@test "a recorded commit that is not a SHA fails" {
    for bad in master v8_6_0 abc123 "$(printf '%040d' 0)x"; do
        standard_fixture
        export MOCK_SOURCE_COMMIT="${bad}"
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "accepted: ${bad}"; return 1; }
        [[ "${output}" == *"not a commit SHA"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "a recorded commit the repo does not have fails" {
    standard_fixture
    export MOCK_SOURCE_COMMIT=0123456789abcdef0123456789abcdef01234567
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -ne 0 ]]
    [[ "${output}" != *"✓"* ]]
}

# --- the test-stage gate ---

@test "master (8.7.0) without a test stage fails" {
    standard_fixture
    write_dockerfile ''
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"has no 'FROM <stage> AS test' stage"* ]]
    [[ ! -s "${MOCK_DOCKER_LOG}" ]]
}

@test "a renamed test stage on master fails" {
    standard_fixture
    write_dockerfile 'FROM production AS tests'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"has no 'FROM <stage> AS test' stage"* ]]
}

@test "a commented-out test stage on master fails" {
    standard_fixture
    write_dockerfile '# FROM production AS test'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
}

@test "8.7.0 and every later version without a test stage fail" {
    for version in 8.7.0 8.7.1 8.8.0 8.10.0 9.0.0 10.0.0; do
        standard_fixture "${version}"
        write_dockerfile ''
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "skipped on ${version}"; return 1; }
        [[ "${output}" != *"::notice::"* ]]
        [[ "${output}" == *"for OpenEMR ${version} has no"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "each version before 8.7.0 without a test stage skips without touching docker" {
    for version in 7.0.4 8.0.0 8.2.1 8.3.0 8.4.1 8.5.0 8.6.0 8.6.9; do
        standard_fixture "${version}"
        write_dockerfile ''
        : > "${MOCK_DOCKER_LOG}"
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 0 ]] || { echo "failed on ${version}"; return 1; }
        [[ "${output}" == *"::notice::OpenEMR ${version} predates ${DOCKERFILE}'s test stage"* ]]
        [[ ! -s "${MOCK_DOCKER_LOG}" ]]
        rm -rf "${CWD}/source"
    done
}

@test "the branch name plays no part: a sync branch of rel-860 skips" {
    standard_fixture 8.6.0
    write_dockerfile ''
    export BRANCH=sync-byte-identical/rel-860
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"::notice::OpenEMR 8.6.0 predates"* ]]
}

@test "the branch name plays no part: master code on a rel-named branch fails" {
    standard_fixture 8.7.0
    write_dockerfile ''
    export BRANCH=rel-860
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" != *"::notice::"* ]]
}

@test "a missing version file fails before docker runs" {
    standard_fixture
    export VERSION_FILE="${CWD}/nope/version.php"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"version file not found"* ]]
    [[ ! -s "${MOCK_DOCKER_LOG}" ]]
}

@test "an unreadable version fails instead of skipping" {
    standard_fixture
    write_dockerfile ''
    printf '%s\n' '<?php' "\$v_major = '8';" "\$v_minor = 'x';" > "${VERSION_FILE}"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"cannot read the version from"* ]]
    [[ "${output}" != *"::notice::"* ]]
}

@test "a version before 8.7.0 with a test stage is checked, not skipped" {
    standard_fixture 8.6.0
    image_add phpunit.xml
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" != *"::notice::"* ]]
    [[ "${output}" == *"  phpunit.xml"* ]]
}

@test "the stage match ignores case and surrounding blanks" {
    standard_fixture
    write_dockerfile '  from Production as TEST  '
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

@test "a test stage built from any stage counts" {
    standard_fixture
    write_dockerfile 'FROM base AS test'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

# --- SOURCE_REF: an image built from a named ref (binary) ---

@test "SOURCE_REF checks an image that records no commit against that ref" {
    standard_fixture
    git -C "${SOURCE_REPO}" tag v1_0_0
    local tagged
    tagged=$(git -C "${SOURCE_REPO}" rev-parse HEAD)
    add_source_file docs/later.txt
    export MOCK_SOURCE_COMMIT=ABSENT SOURCE_REF=refs/tags/v1_0_0
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"of ${tagged} and none of"* ]]
}

@test "SOURCE_REF still fails on a leaked export-ignored file" {
    standard_fixture
    git -C "${SOURCE_REPO}" tag v1_0_0
    export MOCK_SOURCE_COMMIT=ABSENT SOURCE_REF=refs/tags/v1_0_0
    image_add tests/bootstrap.php
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  tests"* ]]
}

@test "a SOURCE_REF the repo does not have fails" {
    standard_fixture
    export MOCK_SOURCE_COMMIT=ABSENT SOURCE_REF=refs/tags/v9_9_9
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"cannot fetch refs/tags/v9_9_9"* ]]
}

# --- CHECK_ARCHIVED=false: an image that trims archived files (binary) ---

@test "CHECK_ARCHIVED=false lets the image miss an archived file" {
    standard_fixture
    rm "${MOCK_IMAGE_ROOT}/docs/café.txt"
    export CHECK_ARCHIVED=false
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"carries version.php and the build outputs (archived-file check off)"* ]]
}

@test "the same missing archived file fails with the default CHECK_ARCHIVED" {
    standard_fixture
    rm "${MOCK_IMAGE_ROOT}/docs/café.txt"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  docs/café.txt"* ]]
}

@test "CHECK_ARCHIVED=false still requires version.php and the build outputs" {
    for gone in version.php vendor/autoload.php public; do
        standard_fixture
        rm -r "${MOCK_IMAGE_ROOT}/${gone}"
        export CHECK_ARCHIVED=false
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "passed without ${gone}"; return 1; }
        [[ "${output}" == *"  ${gone}"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "CHECK_ARCHIVED=false still fails on a leaked export-ignored file" {
    standard_fixture
    image_add phpunit.xml
    export CHECK_ARCHIVED=false
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  phpunit.xml"* ]]
}

@test "CHECK_ARCHIVED other than true or false fails before docker runs" {
    standard_fixture
    export CHECK_ARCHIVED=no
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"CHECK_ARCHIVED must be true or false, not 'no'"* ]]
    [[ ! -s "${MOCK_DOCKER_LOG}" ]]
}

# --- sanity guards on the computed lists ---

@test "a source whose tests are not export-ignored trips the sentinel guard" {
    export IMAGE=openemr/openemr:check
    write_version 8.7.0
    make_source_repo
    sed -i.bak '/^tests\/ export-ignore$/d' "${SOURCE_REPO}/.gitattributes"
    rm -f "${SOURCE_REPO}/.gitattributes.bak"
    git -C "${SOURCE_REPO}" commit --quiet -am 'ship tests'
    make_image_root
    write_dockerfile 'FROM production AS test'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"tests/bootstrap.php is not among the export-ignored files of"* ]]
}

@test "a source that ships part of tests/ trips the directory sentinel" {
    export IMAGE=openemr/openemr:check
    write_version 8.7.0
    make_source_repo 'tests/bootstrap.php export-ignore'
    sed -i.bak '/^tests\/ export-ignore$/d' "${SOURCE_REPO}/.gitattributes"
    rm -f "${SOURCE_REPO}/.gitattributes.bak"
    git -C "${SOURCE_REPO}" commit --quiet -am 'ship the rest of tests'
    make_image_root
    write_dockerfile 'FROM production AS test'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"tests/ is not among the export-ignored directories of"* ]]
}

@test "a source without version.php trips the archive guard" {
    standard_fixture
    git -C "${SOURCE_REPO}" rm --quiet version.php docs/version-link.php
    git -C "${SOURCE_REPO}" commit --quiet -m 'drop version'
    make_image_root
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"has no version.php"* ]]
}

# --- docker interactions ---

@test "BUILD_CONTEXT builds the final stage under IMAGE before checking" {
    standard_fixture
    export BUILD_CONTEXT=docker/release
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    grep -qx 'build --target final --tag openemr/openemr:check docker/release' "${MOCK_DOCKER_LOG}"
}

@test "without BUILD_CONTEXT nothing is built" {
    standard_fixture
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    ! grep -q '^build' "${MOCK_DOCKER_LOG}"
}

@test "an image not present locally is pulled" {
    standard_fixture
    export MOCK_DOCKER_IMAGE_ABSENT=1
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    grep -qx 'pull openemr/openemr:check' "${MOCK_DOCKER_LOG}"
}

@test "a failed pull fails" {
    standard_fixture
    export MOCK_DOCKER_IMAGE_ABSENT=1 MOCK_DOCKER_PULL_FAILS=1
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -ne 0 ]]
    [[ "${output}" != *"✓"* ]]
}

# --- inputs ---

@test "missing IMAGE fails" {
    standard_fixture
    unset IMAGE
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::IMAGE is required"* ]]
}

@test "a missing Dockerfile fails" {
    standard_fixture
    export DOCKERFILE="${CWD}/nope/Dockerfile"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"Dockerfile not found"* ]]
}
