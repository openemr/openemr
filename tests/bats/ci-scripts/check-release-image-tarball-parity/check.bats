# BATS tests for .github/scripts/check-release-image-tarball-parity.sh.
#
# The tarball is a real .tar.gz of a fixture tree. The image is a second
# fixture tree the docker mock serves as the web root, so the script's
# listing runs unchanged on both sides.

load 'helpers'

setup() {
    setup_test_dir
}

teardown() {
    teardown_test_dir
}

# --- passing ---

@test "identical trees pass" {
    standard_fixture
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"✓ openemr/openemr:check matches ${TARBALL}: 1006 entries in the image, 1006 in the tarball, differing only where allowed"* ]]
}

@test "the image's startup scripts are allowed" {
    standard_fixture
    for f in auto_configure.php openemr.sh ssl.sh xdebug.sh; do put image "${f}"; done
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"1010 entries in the image, 1006 in the tarball"* ]]
}

@test "the tarball's webpack cache is allowed" {
    standard_fixture
    put tarball .webpack-cache/themes-production/0.pack
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

@test "the composer files that differ by design are allowed" {
    standard_fixture
    put image vendor/composer/autoload_real.php apcu
    put image vendor/composer/installed.php no-version
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

@test "lists the image over docker run, in the web root" {
    standard_fixture
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    # The listing script spans lines, so the logged call does too.
    grep -q '^run --rm -i --entrypoint sh openemr/openemr:check -c ' "${MOCK_DOCKER_LOG}"
    grep -q ' sh /var/www/localhost/htdocs/openemr$' "${MOCK_DOCKER_LOG}"
}

# --- differences ---

@test "a file only in the image fails" {
    standard_fixture
    put image vendor/foo/docs/README.md
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::1 files only in the image (the tarball does not ship them):"* ]]
    [[ "${output}" == *"  vendor/foo/docs/README.md"* ]]
    [[ "${output}" == *"docker/release/Dockerfile must build its tree the way tools/release/src/PackageAssembler.php does."* ]]
}

@test "an allowed startup script name below the root still fails" {
    standard_fixture
    put image sub/openemr.sh
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  sub/openemr.sh"* ]]
}

@test "a file only in the tarball fails" {
    standard_fixture
    put tarball public/assets/extra.js
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::1 files only in the tarball (the image does not ship them):"* ]]
    [[ "${output}" == *"  public/assets/extra.js"* ]]
}

@test "the webpack-cache allowance covers only that directory" {
    standard_fixture
    put tarball .webpack-cache-old/x
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  .webpack-cache-old/x"* ]]
}

@test "different contents fail" {
    standard_fixture
    put image src/gen/f7.php changed
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::1 files whose contents differ between the image and the tarball:"* ]]
    [[ "${output}" == *"  src/gen/f7.php"* ]]
}

@test "paths with spaces are compared whole" {
    standard_fixture
    put image "Documentation/Process Guides/a guide.txt" changed
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  Documentation/Process Guides/a guide.txt"* ]]
}

@test "a symlink on one side and a file on the other fails" {
    standard_fixture
    rm "${MOCK_IMAGE_ROOT}/public/version-link.php"
    echo '<?php' > "${MOCK_IMAGE_ROOT}/public/version-link.php"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  public/version-link.php"* ]]
}

@test "a symlink retargeted on one side fails" {
    standard_fixture
    rm "${MOCK_IMAGE_ROOT}/public/version-link.php"
    ln -s ../other.php "${MOCK_IMAGE_ROOT}/public/version-link.php"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::1 files whose contents differ between the image and the tarball:"* ]]
    [[ "${output}" == *"  public/version-link.php"* ]]
}

@test "a symlink with the same target on both sides passes" {
    standard_fixture
    ln -s "../Documentation/Process Guides" "${MOCK_IMAGE_ROOT}/public/guides link"
    ln -s "../Documentation/Process Guides" "${TREE_ROOT}/openemr-9.9.9/public/guides link"
    pack_tarball
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
}

@test "every kind of difference is reported in one run" {
    standard_fixture
    put image only-image.txt
    put tarball only-tarball.txt
    put image src/gen/f1.php changed
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"  only-image.txt"* ]]
    [[ "${output}" == *"  only-tarball.txt"* ]]
    [[ "${output}" == *"  src/gen/f1.php"* ]]
}

@test "a long list is cut at 50 entries" {
    standard_fixture
    for ((i = 0; i < 60; i++)); do put image "extra/e${i}"; done
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::60 files only in the image"* ]]
    [[ "${output}" == *"  ... and 10 more"* ]]
}

# --- version gate ---

@test "GATE_ONLY prints run=true for 8.7.0 and later" {
    for v in 8.7.0 8.7.1 8.10.0 9.0.0; do
        write_version "${v}"
        GATE_ONLY=true run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 0 ]]
        [[ "${output}" == "run=true" ]]
    done
}

@test "GATE_ONLY prints run=false before 8.7.0" {
    for v in 7.0.4 8.0.0 8.6.0 8.6.9; do
        write_version "${v}"
        GATE_ONLY=true run bash "${CHECK_SCRIPT}"
        [[ ${status} -eq 0 ]]
        [[ "${output}" == "run=false" ]]
    done
}

@test "GATE_ONLY needs no image or tarball" {
    write_version 8.7.0
    GATE_ONLY=true run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ ! -s "${MOCK_DOCKER_LOG}" ]]
}

@test "a release before 8.7.0 skips with a notice" {
    write_version 8.6.0
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 0 ]]
    [[ "${output}" == *"::notice::OpenEMR 8.6.0 predates the image build matching the tarball's (8.7.0); skipping the parity check"* ]]
    [[ ! -s "${MOCK_DOCKER_LOG}" ]]
}

@test "a missing version file fails" {
    export VERSION_FILE="${CWD}/nope.php"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::version file not found: ${CWD}/nope.php"* ]]
}

@test "an unreadable version fails" {
    export VERSION_FILE="${CWD}/version.php"
    echo '<?php' > "${VERSION_FILE}"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::cannot read the version from ${VERSION_FILE} (got '..')"* ]]
}

# --- inputs and guards ---

@test "a missing IMAGE fails" {
    standard_fixture
    unset IMAGE
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::IMAGE is required"* ]]
}

@test "a missing TARBALL fails" {
    standard_fixture
    unset TARBALL
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::TARBALL is required"* ]]
}

@test "a tarball that does not exist fails" {
    standard_fixture
    export TARBALL="${CWD}/missing.tar.gz"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::tarball not found: ${CWD}/missing.tar.gz"* ]]
}

@test "a tarball that is not a tarball fails" {
    standard_fixture
    echo junk > "${TARBALL}"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::cannot extract ${TARBALL}"* ]]
}

@test "a tarball without a single top directory fails" {
    standard_fixture
    mkdir "${TREE_ROOT}/second"
    pack_tarball
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::${TARBALL} must unpack to a single directory"* ]]
}

@test "a failing docker run fails" {
    standard_fixture
    export MOCK_DOCKER_RUN_FAILS=1
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::cannot list /var/www/localhost/htdocs/openemr in openemr/openemr:check"* ]]
}

@test "too few files in the image fails" {
    standard_fixture
    export MOCK_IMAGE_ROOT="${CWD}/small"
    mkdir -p "${MOCK_IMAGE_ROOT}"
    echo x > "${MOCK_IMAGE_ROOT}/version.php"
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::only 1 files listed in openemr/openemr:check; the listing failed"* ]]
}

@test "too few files in the tarball fails" {
    standard_fixture
    export TREE_ROOT="${CWD}/small-tree"
    mkdir -p "${TREE_ROOT}/openemr-9.9.9"
    echo x > "${TREE_ROOT}/openemr-9.9.9/version.php"
    pack_tarball
    run bash "${CHECK_SCRIPT}"
    [[ ${status} -eq 1 ]]
    [[ "${output}" == *"::error::only 1 files listed in ${TARBALL}; the listing failed"* ]]
}
