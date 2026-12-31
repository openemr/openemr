# Coverage Collection for E2E, API, WebUi, and Inferno Tests

This directory contains scripts for capturing code coverage during end-to-end (E2E), API, WebUi, and Inferno certification tests.

These suites drive the app over HTTP, so the code they exercise runs in the web server, not in the PHPUnit process. PHPUnit's own coverage only sees the test files. The scripts here record what the server runs for each request.

## How It Works

### 1. Prepend/Shutdown Bookends (`auto_prepend.php`)

A PHP auto-prepend script runs before every HTTP request during E2E, API, WebUi, and Inferno tests:

- **Prepend**: Starts coverage collection (pcov, or Xdebug) when `ENABLE_COVERAGE=true`
- **Shutdown**: Captures raw coverage data at request end and saves to:
  - `/tmp/openemr-coverage/e2e/coverage.e2e.*.raw.php` for requests outside `/apis/`
  - `/tmp/openemr-coverage/api/coverage.api.*.raw.php` for `/apis/` requests
  - `/tmp/openemr-coverage/inferno/coverage.inferno.*.raw.php` for Inferno tests

Each file contains a raw coverage array from a single HTTP request. The subdirectory is chosen by:
- `INFERNO_TEST=true` environment variable → `inferno`
- Request URI contains `/apis/*` → `api`
- Otherwise → `e2e`

The subdirectory reflects the request, not the suite. In `test.yml`, each suite runs against its own stack, so every file under `/tmp/openemr-coverage` belongs to that suite: the API suite's `/oauth2/` requests land in `e2e/`, and so do the WebUi suite's `/interface/` and `/portal/` requests.

### 2. Setup (`setup_e2e_bookends` in `ciLibrary.source`)

Configures PHP to auto-prepend the coverage script:
- Adds `auto_prepend_file` INI directive pointing to `ci/auto_prepend.php`
- Restarts web server to apply configuration
- Verifies prepend/shutdown handlers execute via marker files

### 3. Conversion (`convert-coverage` via `convert_coverage` helper)

After tests complete, the `convert_coverage()` shell helper (in `ciLibrary.source`) runs the
`convert-coverage` CLI tool **inside the Docker container** via `_exec`. This is critical because
the raw coverage arrays contain absolute container paths (e.g., `/var/www/localhost/htdocs/openemr/src/Foo.php`)
that only resolve inside the container.

The helper passes `--coverage-filter` for each source directory so the CodeCoverage `Filter` is
populated with real files, which the Clover writer needs to produce a non-empty report.

The `convert-coverage` CLI tool:
- Loads every `*.raw.php` file under the input directory, including its subdirectories
- Populates the coverage filter from `--coverage-filter` directories
- Merges them into a single `CodeCoverage` object
- Outputs `.cov` file (PHPUnit format) and Clover XML report

Examples using the shell helper (from `ci/ciLibrary.source`):
```bash
. ci/ciLibrary.source
convert_coverage /tmp/openemr-coverage /dev/null --clover=coverage.webui.clover.xml
convert_coverage /tmp/openemr-coverage/inferno /dev/null --clover=coverage.inferno-http.clover.xml
```

## Environment Variables

- `OPENEMR_ENABLE_CI_PHP=1` - Enables CI scripts (set in docker-compose)
- `ENABLE_COVERAGE=true` - Activates coverage collection
- `INFERNO_TEST=true` - Identifies requests as Inferno certification tests
- `XDEBUG_ON=1` - Enables Xdebug
- `XDEBUG_MODE=coverage` - Sets Xdebug to coverage mode

## Files

- `auto_prepend.php` - Auto-prepend script with coverage hooks (supports E2E, API, WebUi, and Inferno tests)
- `convert-coverage` - Generic Symfony Console CLI tool to merge raw coverage files
- `ciLibrary.source` - Contains `setup_e2e_bookends()`, `configure_coverage()`, and `convert_coverage()`
- `inferno/run.sh` - Contains `collect_inferno_coverage()` for Inferno-specific coverage handling

## GitHub Actions Workflow

In `.github/workflows/test.yml`, each suite runs in its own job. For the `api`, `e2e`, and `webui` suites, the coverage process happens in these steps:

1. **Setup auto_prepend for coverage** - Calls `setup_e2e_bookends()` to configure auto-prepend
2. **Run tests** - `build_test <suite>` runs PHPUnit, collecting the test files' own coverage into `coverage.<suite>-tests.clover.xml`
3. **Convert server-side coverage to Clover XML** - Runs `convert_coverage /tmp/openemr-coverage` inside the container, writing `coverage.<suite>.clover.xml`
4. **Upload test coverage to Codecov** - Uploads the server-side report with the `<suite>-<config>` flag
5. **Upload test file coverage to Codecov** - Uploads the test-file report with the `<suite>-tests-<config>` flag

Other suites (`services`, `email`, and so on) call PHP classes in-process, so PHPUnit's coverage alone covers them, uploaded with the `<suite>-<config>` flag.

### For Inferno Tests (in `.github/workflows/inferno-test.yml`):
1. **Run Inferno Certification Tests** - Runs `ci/inferno/run.sh` with `ENABLE_COVERAGE=true`, `INFERNO_TEST=true`, and Xdebug enabled
   - Calls `configure_coverage()` to set up Xdebug
   - Calls `setup_e2e_bookends()` to enable auto-prepend for HTTP request coverage
   - Runs PHPUnit certification tests with `--coverage-php` to capture unit test coverage
   - After tests complete, calls `collect_inferno_coverage()` to:
     - Run `convert_coverage` inside the container to convert raw HTTP coverage files
     - Generate `coverage.inferno-http.clover.xml`
2. **Upload Inferno test results to Codecov** - Uploads the JUnit results with the `inferno-certification-php<version>` flag
3. **Upload PHPUnit coverage to Codecov** - Uploads the PHPUnit-only clover XML report with the `inferno-phpunit-php<version>` flag
4. **Upload HTTP coverage to Codecov** - Uploads the HTTP request clover XML report with the `inferno-http-php<version>` flag
5. **Upload JUnit test results and coverage artifacts to GitHub** - Saves the JUnit results and both coverage reports as GitHub artifacts

Codecov accepts one flag per upload, and each upload needs its own flag so
carryforward doesn't mix them up.

## When Codecov Reports on a Pull Request

Coverage arrives over about 15 minutes, from jobs in several workflows. Codecov waits for CI before it reports (`codecov.notify.wait_for_ci`, on by default), but it reads commit statuses only, and GitHub Actions jobs create check runs. `.github/workflows/coverage-status.yml` therefore sets a `ci/coverage-tests` commit status on each pull request: pending while a workflow that uploads coverage is running, success when none is.

- A failed or cancelled test run counts as finished, so Codecov still reports on what was uploaded.
- Every half hour, a scheduled run releases a pull request whose status was left pending.
- When a new workflow uploads coverage for pull requests, add its name to both `coverage-status.yml` and `.github/scripts/coverage-status.sh`.

## Workflow Diagram

```mermaid
flowchart TD
    A[Test Starts - E2E, API, WebUi, or Inferno] --> B[HTTP Request]
    B --> C[auto_prepend.php picks a subdirectory]
    C --> D{Request?}
    D -->|INFERNO_TEST=true| E[save to /tmp/openemr-coverage/inferno/]
    D -->|/apis/*| F[save to /tmp/openemr-coverage/api/]
    D -->|Other| G[save to /tmp/openemr-coverage/e2e/]
    E --> H[PHP executes application code]
    F --> H
    G --> H
    H --> I[Shutdown handler saves raw coverage]
    I --> J{More requests?}
    J -->|Yes| B
    J -->|No| L[convert_coverage runs inside container]
    L --> M[Output: coverage.SUITE.clover.xml]
    M --> N[Upload to Codecov with the suite's flag]
```

## Why This Approach?

- **Unified infrastructure**: Same prepend/convert scripts for E2E, API, WebUi, and Inferno tests
- **Minimal overhead**: Prepend/shutdown only capture raw data
- **No test changes**: Works transparently with existing tests
- **Standard format**: Outputs PHPUnit-compatible `.cov` files and Clover XML
- **Dual coverage**: Each HTTP suite reports both the server-side code it reached and its own test files, under separate flags
