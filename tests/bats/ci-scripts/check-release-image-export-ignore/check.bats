# BATS tests for .github/scripts/check-release-image-export-ignore.sh.
#
# The source repo is a real git repo (helpers.bash), so the export-ignore
# list comes from real `git archive`. The image is a fixture directory the
# docker mock serves as the web root, so the script's in-container probe
# runs unchanged.

load 'helpers'

setup() {
    setup_test_dir
}

teardown() {
    teardown_test_dir
}

# --- passing image ---

@test "image with exactly the archived tree passes" {
    standard_fixture
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"✓ openemr/openemr:check carries the shipped tree and none of the"* ]]
    [[ "${output}" != *"::error::"* ]]
}

@test "non-ASCII and symlinked shipped files are not reported as leaks" {
    standard_fixture
    [[ -e "${MOCK_IMAGE_ROOT}/docs/café.txt" ]]
    [[ -L "${MOCK_IMAGE_ROOT}/docs/version-link.php" ]]
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

@test "docker/production stays shipped while the rest of docker/ is stripped" {
    standard_fixture
    [[ -e "${MOCK_IMAGE_ROOT}/docker/production/docker-compose.yml" ]]
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    mkdir -p "${MOCK_IMAGE_ROOT}/docker/release"
    echo x > "${MOCK_IMAGE_ROOT}/docker/release/Dockerfile"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  docker/release/Dockerfile"* ]]
}

# --- leaks ---

@test "a shipped tests/ file fails and is listed" {
    standard_fixture
    mkdir -p "${MOCK_IMAGE_ROOT}/tests/Unit"
    echo x > "${MOCK_IMAGE_ROOT}/tests/Unit/FooTest.php"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::openemr/openemr:check ships 1 file(s) that .gitattributes marks export-ignore at master"* ]]
    [[ "${output}" == *"  tests/Unit/FooTest.php"* ]]
    [[ "${output}" != *"✓"* ]]
}

@test "each export-ignored path is caught when shipped" {
    for path in phpunit.xml tools/release/x.php ci/run.sh .github/workflows/a.yml .gitattributes tests/bootstrap.php; do
        standard_fixture
        mkdir -p "$(dirname "${MOCK_IMAGE_ROOT}/${path}")"
        echo x > "${MOCK_IMAGE_ROOT}/${path}"
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "not caught: ${path}"; return 1; }
        [[ "${output}" == *"  ${path}"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "a new export-ignore rule is covered without changing the script" {
    export BRANCH=master IMAGE=openemr/openemr:check
    make_source_repo 'newdev/ export-ignore'
    add_source_file newdev/tool.php
    make_image_root
    write_dockerfile 'FROM production AS test'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    mkdir -p "${MOCK_IMAGE_ROOT}/newdev"
    echo x > "${MOCK_IMAGE_ROOT}/newdev/tool.php"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  newdev/tool.php"* ]]
}

@test "a shipped symlink at an export-ignored path is caught" {
    standard_fixture
    ln -s version.php "${MOCK_IMAGE_ROOT}/phpunit.xml"
    rm -f "${MOCK_IMAGE_ROOT}/version.php"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  phpunit.xml"* ]]
}

@test "more than 50 leaks are truncated with a count" {
    standard_fixture
    local i
    for i in $(seq 1 60); do add_source_file "tests/Gen/T${i}.php"; done
    make_image_root
    mkdir -p "${MOCK_IMAGE_ROOT}/tests/Gen"
    for i in $(seq 1 60); do echo x > "${MOCK_IMAGE_ROOT}/tests/Gen/T${i}.php"; done
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"ships 60 file(s)"* ]]
    [[ "${output}" == *"... and 10 more"* ]]
}

# --- shipped tree must be there ---

@test "a missing required path fails" {
    for path in version.php interface library src sql vendor public; do
        standard_fixture
        rm -rf "${MOCK_IMAGE_ROOT:?}/${path}"
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "not caught: ${path}"; return 1; }
        [[ "${output}" == *"::error::openemr/openemr:check is missing ${path}, which every shipped image carries"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "an empty image fails instead of passing vacuously" {
    standard_fixture
    rm -rf "${MOCK_IMAGE_ROOT:?}"/* "${MOCK_IMAGE_ROOT:?}"/.[!.]*
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"is missing version.php"* ]]
}

@test "a missing web root fails instead of passing vacuously" {
    standard_fixture
    export MOCK_IMAGE_ROOT="${CWD}/no-such-root"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -ne 0 ]]
    [[ "${output}" != *"✓"* ]]
}

# --- the test-stage gate ---

@test "master without a test stage fails" {
    standard_fixture master
    write_dockerfile ''
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"has no 'FROM production AS test' stage"* ]]
    [[ ! -s "${MOCK_DOCKER_LOG}" ]]
}

@test "a renamed test stage on master fails" {
    standard_fixture master
    write_dockerfile 'FROM production AS tests'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"has no 'FROM production AS test' stage"* ]]
}

@test "a commented-out test stage on master fails" {
    standard_fixture master
    write_dockerfile '# FROM production AS test'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
}

@test "future and unknown branches without a test stage fail" {
    for branch in rel-870 rel-900 rel-810 feature/x rel-860-hotfix main; do
        standard_fixture "${branch}"
        write_dockerfile ''
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 1 ]] || { echo "skipped on ${branch}"; return 1; }
        [[ "${output}" != *"::notice::"* ]]
        rm -rf "${CWD}/source"
    done
}

@test "each legacy branch without a test stage skips without touching docker" {
    for branch in rel-800 rel-820 rel-830 rel-840 rel-850 rel-860; do
        standard_fixture "${branch}"
        write_dockerfile ''
        : > "${MOCK_DOCKER_LOG}"
        run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 0 ]] || { echo "failed on ${branch}"; return 1; }
        [[ "${output}" == *"::notice::${branch} predates the release Dockerfile's test stage"* ]]
        [[ ! -s "${MOCK_DOCKER_LOG}" ]]
        rm -rf "${CWD}/source"
    done
}

@test "a legacy branch with a test stage is checked, not skipped" {
    standard_fixture rel-860
    echo x > "${MOCK_IMAGE_ROOT}/phpunit.xml"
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

# --- sanity guards on the computed list ---

@test "a source whose tests are not export-ignored trips the sentinel guard" {
    export BRANCH=master IMAGE=openemr/openemr:check
    make_source_repo
    sed -i.bak '/^tests\/ export-ignore$/d' "${SOURCE_REPO}/.gitattributes"
    rm -f "${SOURCE_REPO}/.gitattributes.bak"
    git -C "${SOURCE_REPO}" commit --quiet -am 'ship tests'
    make_image_root
    write_dockerfile 'FROM production AS test'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"tests/bootstrap.php is not among the export-ignored files of master"* ]]
}

@test "a source without version.php trips the archive guard" {
    standard_fixture
    git -C "${SOURCE_REPO}" rm --quiet version.php docs/version-link.php
    git -C "${SOURCE_REPO}" commit --quiet -m 'drop version'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"has no version.php"* ]]
}

# --- source ref resolution ---

@test "SOURCE_REF defaults to the Dockerfile's ARG OPENEMR_VERSION" {
    standard_fixture
    git -C "${SOURCE_REPO}" branch rel-x
    write_dockerfile 'FROM production AS test' 'ARG OPENEMR_VERSION=rel-x'
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"export-ignored files of rel-x"* ]]
}

@test "an explicit SOURCE_REF overrides the Dockerfile default" {
    standard_fixture
    git -C "${SOURCE_REPO}" tag v9_9_9
    export SOURCE_REF=v9_9_9
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"export-ignored files of v9_9_9"* ]]
}

@test "a SHA SOURCE_REF works" {
    standard_fixture
    SOURCE_REF=$(git -C "${SOURCE_REPO}" rev-parse HEAD)
    export SOURCE_REF
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"export-ignored files of ${SOURCE_REF}"* ]]
}

@test "the check uses the tree at SOURCE_REF, not the repo's latest" {
    standard_fixture
    git -C "${SOURCE_REPO}" tag v1
    add_source_file later/dev.php
    printf '%s\n' 'later/ export-ignore' >> "${SOURCE_REPO}/.gitattributes"
    git -C "${SOURCE_REPO}" commit --quiet -am 'ignore later'
    mkdir -p "${MOCK_IMAGE_ROOT}/later"
    echo x > "${MOCK_IMAGE_ROOT}/later/dev.php"
    export SOURCE_REF=v1
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    export SOURCE_REF=master
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  later/dev.php"* ]]
}

@test "no SOURCE_REF and no ARG default fails" {
    standard_fixture
    write_dockerfile 'FROM production AS test' ''
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"SOURCE_REF is unset"* ]]
}

@test "an unclonable SOURCE_REF fails" {
    standard_fixture
    export SOURCE_REF=no-such-ref
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -ne 0 ]]
    [[ "${output}" != *"✓"* ]]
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

@test "missing BRANCH fails" {
    standard_fixture
    unset BRANCH
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::BRANCH is required"* ]]
}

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
