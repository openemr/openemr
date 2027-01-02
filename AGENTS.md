# OpenEMR Development Guide

## Project Structure

```
/src/              - Modern PSR-4 code (OpenEMR\ namespace)
/library/          - Legacy procedural PHP code
/interface/        - Web UI controllers and templates
/templates/        - Smarty/Twig templates
/tests/            - Test suite (unit, e2e, api, services)
/sql/              - Database schema and migrations
/public/           - Static assets
/docker/           - Docker configurations
/modules/          - Custom and third-party modules
```

## Architecture & target patterns

The target architecture — the layered design we are migrating toward, the strangler-fig
approach for legacy code, and the per-subsystem conventions — is documented in
[`docs/architecture/`](docs/architecture/README.md). **Consult it before making
architecture-affecting changes or opening a PR.** Start at the hub
([`docs/architecture/README.md`](docs/architecture/README.md)); it carries the decision
gate and a routing table to the detailed sub-documents — open only the one your change
touches.

Read the relevant `docs/architecture/` document first when your change touches any of:

- a **form** or encounter form, LBF/LBT, or the tabbed UI / menus / tabs
- the **database schema** (DDL), a migration, or `sql/database.sql`
- a **database query** or data access
- **file I/O**, document storage, or uploads
- a **permission / ACL** check, or authentication
- **encryption** or key management
- **internationalization** (user-facing strings)
- a **REST/FHIR endpoint** (building one, or reusing one instead of reimplementing)
- **deprecating** a function, or choosing/retiring a **library or runtime**
  (e.g. jQuery, Knockout, Angular, Node.js, Smarty)
- the **patient portal** (see [`docs/architecture/portal.md`](docs/architecture/portal.md))
- **compliance-governed output** — C-CDA, FHIR/US Core/SMART, QRDA/CQM, Direct secure
  messaging, standard code systems/OIDs, or API app registration/approval (see
  [`docs/architecture/compliance.md`](docs/architecture/compliance.md)); a change that passes
  CI can still break ONC certification

These documents own the structural "why"; this file owns the line-level mechanics below.

## Technology Stack

- **PHP:** 8.4+ required
- **Backend:** Laminas MVC, Symfony components
- **Templates:** Twig 3.x (modern), Smarty 4.5 (legacy)
- **Frontend:** Angular 1.8, jQuery 3.7, Bootstrap 4.6
- **Build:** Webpack 5, SASS
- **Database:** MySQL via Doctrine DBAL 4.x (ADODB surface API for legacy code)
- **Testing:** PHPUnit 12, Jest 29
- **Static Analysis:** PHPStan level 10, Rector, custom rules in `tests/PHPStan/Rules/`

## Local Development

See `CONTRIBUTING.md` for full setup instructions. Quick start:

```bash
cd docker/development-easy
docker compose up --detach --wait
```

- **App URL:** http://localhost:8300/ or https://localhost:9300/
- **Login:** `admin` / `pass`
- **phpMyAdmin:** http://localhost:8310/

## AI agent environments

If you use an AI coding agent (Claude Code, Codex, etc.) against this repo, sandbox configurations for running the agent without giving it your host filesystem or host Docker daemon are documented in [CONTRIBUTING.md's AI Agent Development Environment section](CONTRIBUTING.md#ai-agent-development-environment). Any environment that satisfies the rules below works; the list there is a starting point, not a requirement.

## Working in a git worktree

OpenEMR supports concurrent development across branches via git worktrees
managed by `openemr-cmd worktree` (see `CONTRIBUTING.md` for the full feature
set). Skip this section if the working directory does not match
`*/openemr-wt-<slug>/` — that path is the signal you are inside a managed
worktree, where `<slug>` is the branch label. `openemr-cmd worktree list`
confirms.

**Never use raw `git worktree add`, `git worktree remove`, or
`git worktree move` against this repo**, except to undo a raw `git worktree
add` as described below. The `openemr-cmd worktree` script
owns state that bare git does not: a JSON state file tracking each worktree,
a per-worktree compose override with its assigned port offset, and a
generated `.env`. Bypassing it leaves orphaned state files, port collisions
between worktrees, and broken compose stacks that the script can no longer
recover. Always use `openemr-cmd worktree` subcommands instead — `add`,
`remove`, `up`, `down`, `start`, `stop`, `exec`, `set-env`, `list`, `regen`,
`prune`.

Even for tasks where it feels like you don't need a docker stack (docs-only
PRs, branch checkouts for review), still use `openemr-cmd worktree add
<branch> --start` (`-b` if the branch is new). The `git commit` hook routes
via openemr-cmd into the worktree's container, so without a state entry
pointing the hook at a running stack, commits fail with `Could not
automatically determine target OpenEMR container`. Raw `git worktree add`
skips both the state registration and the stack. If you already made that
mistake, recovery is `git worktree remove <path>` then `openemr-cmd worktree
add <branch> --start` (omit `-b` since the branch persists).

When `-b` is supplied, the new branch is based on canonical
`openemr/openemr` master, fetched directly from GitHub at the time of the
command — *not* the primary repo's HEAD. Override with `--base <ref>`,
which accepts two forms: a URL (optionally `#<ref>`, e.g.
`https://github.com/openemr/openemr.git#rel-810`) for a freshly-fetched
base, or any git `<commit-ish>` (local branch, `origin/master`, tag, SHA,
`HEAD`) resolved locally with no fetch. Because the primary's HEAD is
never read or modified on the default path, concurrent worktree creation
by multiple agents is safe regardless of which branch happens to be
checked out in the primary.

**Never use `git fetch ... --update-head-ok` in the primary openemr repo,
regardless of remote or URL.** It overwrites the current branch's ref
without updating the working tree, leaving the index showing "staged
deletions of everything new on master" — a stray `git commit` after that
wipes recent work. Use `git pull` or plain `git fetch` (then read via
tracking ref) instead.

**Agents don't create or push new commits directly to `master`/`main`.**
Feature work lives on a feature branch created via `openemr-cmd worktree
add <branch> -b`. Syncing your fork's `master` to upstream (fetch upstream
→ fast-forward local master → push origin master) is fine — that's
mirroring an authoritative ref, not new work.

If `openemr-cmd worktree list` shows entries with status `missing` or
`invalid` (and a footer `(N stale state entries — run "openemr-cmd worktree
prune" to clean up; directories on disk are left intact)`), a worktree's
state has drifted from disk/git reality. Run `openemr-cmd worktree prune`
to remove those state entries — never hand-edit `.worktrees.json`. If
instead the footer reads `(N entries have missing compose files — run
"openemr-cmd worktree regen <branch>" to regenerate)`, the directory is
intact but its compose files are gone; use `regen`, not `prune`.
`openemr-cmd worktree remove <branch>` is also tolerant of an
already-missing directory: it cleans the state entry, skips the destructive
steps, and prints a manual hint for any leftover docker resources.

When running commands against a worktree's containers, use
`openemr-cmd worktree exec <branch> <cmd>` rather than
`cd docker/development-easy && docker compose exec openemr ...`. The `exec`
subcommand resolves the worktree's `openemr` container by compose project
labels; the bare `docker compose` form will hit the wrong stack (or none)
because each worktree has a distinct compose project name and port offset.
Any standard `openemr-cmd` command works through `exec` — `ut`, `at`, `et`,
`php-log`, `shell`, `drid`, etc.

For short pauses, prefer `worktree stop` / `worktree start` over
`worktree down` / `worktree up`. `stop`/`start` pause and resume existing
containers (data preserved, much faster); `down`/`up` recreates them.

`worktree add` accepts an `--env` flag selecting which docker environment
comes up: `easy` (default: full dev stack with Selenium, CouchDB, Mailpit),
`easy-light` (drops Selenium/CouchDB/Mailpit for faster boot; suits
lint/refactor passes with no DB needs), or `easy-redis` (adds
Redis/Sentinel for session or cache work). When in doubt, `easy`.

Each worktree gets an integer port offset assigned at `worktree add` time
(shown by `openemr-cmd worktree list`). Service ports derive from that
offset:

| Service    | Formula       | Offset 1 example |
|------------|---------------|------------------|
| HTTPS      | 9300 + offset | 9301             |
| HTTP       | 8300 + offset | 8301             |
| phpMyAdmin | 8310 + offset | 8311             |
| MySQL      | 8320 + offset | 8321             |
| Mailpit UI | 8025 + offset | 8026             |
| CouchDB    | 5984 + offset | 5985             |
| Selenium   | 4444 + offset | 4445             |
| Redis      | 6379 + offset | 6380             |

## Testing

Tests run inside the openemr container. Invoke via `openemr-cmd` (the
canonical CLI; see CONTRIBUTING.md for install). Works from any directory.

```bash
# Run all tests
openemr-cmd clean-sweep-tests            # alias: cst

# Individual test suites
openemr-cmd unit-test                    # alias: ut
openemr-cmd api-test                     # alias: at
openemr-cmd e2e-test                     # alias: et
openemr-cmd services-test                # alias: st

# View PHP error log
openemr-cmd php-log                      # alias: pl
```

To target a specific worktree's container from outside it, prefix with
`worktree exec`: `openemr-cmd worktree exec <branch> ut`.

Under the hood each of these is equivalent to running
`docker compose exec openemr /root/devtools <cmd>` from
`docker/development-easy/` — useful as a fallback on environments where
openemr-cmd isn't available (e.g. Windows cmd.exe without WSL2 / Git Bash).

### Isolated tests

Isolated tests run without a database — fast; pure-PHP logic, Twig template
compilation/render tests, etc. Available both in-container (via openemr-cmd,
no host PHP toolchain needed) and on the host directly:

```bash
openemr-cmd phpunit-isolated        # in container (alias: pit)
composer phpunit-isolated           # on host (requires PHP + Composer + vendor/)
```

### Coverage includes test code

Coverage deliberately counts test code as well as application code: seeing
which test lines ran reveals tests that are skipped, never reach their
assertions, or don't run at all. Don't exclude `tests/` from PHPUnit
`<source>` or `codecov.yml` to improve coverage numbers.

### Data providers: mark as `@codeCoverageIgnore`

PHPUnit data provider methods execute *before* coverage instrumentation
starts, so their lines never register as "hit" even though they run on every
test. Without an explicit ignore they show up as uncovered in Codecov
patch-coverage reports and drag the number down for no real reason (a
10-case data provider = 10 spurious "missing" lines on every new test).

Annotate every data provider with the standard comment used elsewhere in
this repo (see `tests/Tests/Isolated/Common/Utils/ValidationUtilsIsolatedTest.php`):

```php
/**
 * @return array<string, array{string, int}>
 *
 * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
 */
public static function exampleProvider(): array
{
    return [
        'case one' => ['input-1', 1],
        'case two' => ['input-2', 2],
    ];
}
```

Use this exact wording so a repo-wide grep finds every provider in one pass.

### Twig template tests

Twig templates have two layers of testing (both isolated):

- **Compilation tests** verify every `.twig` file parses and references valid
  filters/functions/tests. These run automatically over all templates.
- **Render tests** render specific templates with known parameters and compare
  the full HTML output to expected fixture files in
  `tests/Tests/Isolated/Common/Twig/fixtures/render/`.

When modifying a Twig template that has render test coverage, regenerate the
fixture files. **Mutating maintenance command** — overwrites the recorded
expected-output files. Available in-container or on host:

```bash
openemr-cmd update-twig-fixtures    # in container (alias: utf)
composer update-twig-fixtures       # on host
```

Review the diff before committing. See the
[fixtures README](tests/Tests/Isolated/Common/Twig/fixtures/render/README.md)
for details on adding new test cases.

### Layout field rendering tests

`tests/Tests/Services/Common/Layouts/FieldRenderingSnapshotTest.php` is a
**DB-backed** snapshot test (default suite, not isolated) that exercises
each layout-field renderer branch (one per `data_type`/mode in
`library/options.inc.php`) and compares the HTML to recorded fixtures.
When intentionally changing the renderer, regenerate the fixtures:

```bash
openemr-cmd update-layout-field-fixtures    # in container (alias: ulff)
composer update-layout-field-fixtures       # on host
```

Review the diff before committing.

### Browser debugging via Selenium

The dev stack's Selenium container (what `tests/Tests/E2e/Base/BaseTrait.php`
connects to) is a real Chrome session against the running app — and Claude
Code can drive it directly. Anything a logged-in user can do in their
browser is in scope: reproducing user-reported flows, navigating to deep
server-rendered state, exercising JS-heavy interactions, inspecting DOM /
cookies / storage, running arbitrary JS in the page context, screenshotting
what a user actually sees. This lets Claude Code investigate live behaviour
by hand rather than inferring from static source.

Drive it via `symfony/panther` from inside the openemr container. Panther
is already a project dep — the same WebDriver client the E2E suite uses.
Inside the container, the grid is at `http://selenium:4444/wd/hub` and the
app is at `http://openemr` (docker-network aliases — no host ports, no
host packages, no path translation).

**Cross-branch comparison.** From the primary repo's master, run
`openemr-cmd worktree add <new-worktree> -b --start` to spin up a fresh
worktree branching off master, with its own stack on a different port
offset. Then drive Selenium against both stacks from the same
conversation, running the identical flow on each and diffing rendered
HTML, screenshots, or computed state directly. Answers "regression in
my branch or pre-existing in master?" much faster than guessing from
git blame.

Boilerplate — drop into the bind-mounted dir at `tmp/debug.php`, then run
via openemr-cmd, quoting the command as a single string so `sh -c` sees it
intact:

```bash
openemr-cmd worktree exec <worktree> e 'php /var/www/localhost/htdocs/openemr/tmp/debug.php'
# or, against the primary clone's stack (non-worktree mode):
openemr-cmd e 'php /var/www/localhost/htdocs/openemr/tmp/debug.php'
```

```php
<?php
use Symfony\Component\Panther\Client;
require '/var/www/localhost/htdocs/openemr/vendor/autoload.php';
$c = Client::createSeleniumClient('http://selenium:4444/wd/hub', null, 'http://openemr');
// ... drive the session — see Panther / WebDriver docs for the full API ...
$c->quit();
```

Files written under `/var/www/localhost/htdocs/openemr/tmp/` inside the
container appear on host at `<bind-mounted-dir>/tmp/` — handy for
`takeScreenshot()` output that Claude Code can `Read` directly to render
the PNG inline.

## Code Quality

The same composer scripts back every PHP code-quality check, whether
invoked in the openemr container via `openemr-cmd` (no host toolchain
needed) or directly on the host. Pick whichever fits your setup; the
container path is preferred when avoiding a host PHP/Node install.

In container (only requires Docker on host):

```bash
openemr-cmd code-quality                # alias: cq -- full code-quality suite
openemr-cmd phpstan                     # alias: pst
openemr-cmd phpstan-generate            # alias: psg -- regenerate baseline
openemr-cmd phpstan-generate-reset      # alias: pgr -- wipe + regenerate baseline from scratch
openemr-cmd psr12-report                # alias: pr  (composer phpcs)
openemr-cmd psr12-fix                   # alias: pf  (composer phpcbf)
openemr-cmd rector-dry-run              # alias: rd
openemr-cmd rector-process              # alias: rp  (apply changes)
openemr-cmd require-checker             # alias: crc
openemr-cmd composer-checks             # alias: cck (validate + normalize)
openemr-cmd codespell                   # alias: cps
openemr-cmd conventional-commits-check  # alias: ccc
openemr-cmd php-parserror               # alias: pp  (php -l)
openemr-cmd lint-javascript-report      # alias: ljr
openemr-cmd lint-themes-report          # alias: ltr
```

Target a specific worktree's container from outside it:
`openemr-cmd worktree exec <branch> <cmd>` works for any of the above.

On the host (requires local PHP / Composer with `vendor/` populated / Node):

```bash
composer code-quality                # Run all PHP quality checks
composer phpstan                     # Static analysis (level 10)
composer phpstan-baseline            # Regenerate PHPStan baseline
composer phpstan-baseline-reset      # Wipe + regenerate PHPStan baseline from scratch
composer phpcs                       # PHP code style check
composer phpcbf                      # PHP code style auto-fix
composer rector-check                # Code modernization (dry-run)
composer rector-fix                  # Code modernization (apply changes)
composer require-checker             # Detect undeclared dependencies
composer checks                      # Validate composer.json and normalize
composer codespell                   # Spell-check the codebase
composer conventional-commits:check  # Validate commit messages
composer php-syntax-check            # Run php -l on all PHP files

npm run lint:js           # ESLint check
npm run lint:js-fix       # ESLint auto-fix
npm run stylelint         # CSS/SCSS lint
```

## Build Commands

```bash
npm run build             # Production build (webpack + CSS sync)
npm run build:webpack     # Webpack theme compilation (caller provides --mode)
npm run build:webpack:prod  # Webpack production build
npm run build:webpack:dev   # Webpack development build
npm run build:sync        # Sync static CSS to public/themes/
npm run dev               # Dev theme build, static CSS sync, then webpack watch
```

## Coding Standards

- Keep new inline style attributes out of Twig templates; `TwigInlineStyleTest` enforces the shrinking baseline and explicit email/print exemptions.

### Legacy Code Is Not the Standard

OpenEMR's codebase predates modern PHP and contains many antipatterns: global
state, stringly-typed parameters, `$_SESSION` and `$GLOBALS` as a service
locator, untyped arrays passed through multiple layers, and pervasive use of
`empty()` and loose comparisons. These patterns exist for historical reasons,
not because they are correct. Never use existing legacy patterns as
justification for writing new code the same way — follow the standards
documented here instead.

### Formatting and Structure

- **Indentation:** 4 spaces
- **Line endings:** LF (Unix)
- **Namespaces:** PSR-4 with `OpenEMR\` prefix for `/src/`
- New code goes in `/src/`, legacy helpers in `/library/`
- **No direct output:** PHP files don't print. Render through a Twig template
  or return a Symfony `Response`. See
  [ForbiddenDirectOutputRule](.phpstan/README.md#forbiddendirectoutputrule).

### PSR Standards

| Standard | Purpose |
|----------|---------|
| [PSR-1](https://www.php-fig.org/psr/psr-1/) | Basic coding standard (class naming, file structure) |
| [PSR-4](https://www.php-fig.org/psr/psr-4/) | Autoloading |
| [PSR-3](https://www.php-fig.org/psr/psr-3/) | Logger interface (`Psr\Log\LoggerInterface`) |
| [PSR-11](https://www.php-fig.org/psr/psr-11/) | Container interface (`Psr\Container\ContainerInterface`) |
| [PER-CS 3.0](https://www.php-fig.org/per/coding-style/) | Coding style (supersedes PSR-12; adds enums, match, union types) |

Adopt where applicable: [PSR-7](https://www.php-fig.org/psr/psr-7/) (HTTP
messages), [PSR-15](https://www.php-fig.org/psr/psr-15/) (middleware),
[PSR-17](https://www.php-fig.org/psr/psr-17/) (HTTP factories),
[PSR-18](https://www.php-fig.org/psr/psr-18/) (HTTP client),
[PSR-20](https://www.php-fig.org/psr/psr-20/) (clock).

### Database and Global Settings

- **Database:** Use `QueryUtils` for queries.
- **SQL formatting:** Write multi-line SQL as a nowdoc labeled `SQL`
  (`<<<'SQL'`). The `SQL Lint` check and its pre-commit hook format those
  nowdocs with sqruff, configured in `.sqruff`; to run it by hand, use
  `php bin/console --skip-globals openemr:sql-lint --fix <files>`. Give text
  that sqruff cannot parse another label: `MYSQL` for valid MySQL that sqruff
  does not support, `SQLITE` for SQLite, `SQL_UPGRADE` for upgrade scripts with
  `#If` directives.
- **SQL files:** In `sql/*.sql` and in the `.sql` files under
  `interface/forms/` and `interface/modules/`, write keywords, functions, and
  literals in uppercase, column types in lowercase (`int(11)`, `varchar(255)`),
  and commas at line ends. The `SQL Lint` check and the `sql-file-lint` hook check the
  lines a change touches against `sql/.sqruff`; to run it by hand, use
  `php bin/console --skip-globals openemr:sql-file-lint <files>`. Fix findings
  by hand: `sqruff fix` would rewrite every line of the file.
- **Schema changes:** Use the sql_upgrade.php system. DO NOT use Doctrine Migrations yet, it is experimental and not fully adopted.
  - Don't use `AFTER` in upgrade SQL. Column order is cosmetic, and the
    statement fails if the named column is ever missing.
  - Right before merge, rebase on master and check `v_database` in
    `version.php`: your number must be above master's. If master has reached
    or passed it, bump to the next number above master's. If another open PR
    also bumps it, agree with its author which one merges first. A site
    upgrades from the number it's on, so a schema change that merges with a
    number the site already has, the same or lower, never runs there.
- **Audit events for writes in a transaction:** `EventAuditLogger` writes on its
  own connection, so rolling back a transaction doesn't remove an audit row
  written inside it. An event that says a write happened ("turned off X") should
  be queued and written after the outermost commit, so a rollback logs nothing.
  Once the write is committed, a failed audit write must not report the save as
  failed, must not stop the events after it, and must be logged with the event
  in full so the record isn't lost. This is only for events that claim a
  committed write. Access and query events (`QueryAuditor`, patient-record reads)
  are written as they happen and never wait for a commit. The exception is a
  SELECT summary: when SELECT logging is on and the detail is one summary per
  user action, that summary is held until the request ends. A worker killed
  before shutdown loses the summary. It does not lose a write, and it does not
  lose a row recorded in the every-statement detail. Only a read classified as
  a patient-record read is attributed to the chart left open in the session; a
  read classified as a schedule, order, or lab read is not. The category comes
  from the first matching table, so a schedule query that joins `patient_data`
  counts as a patient-record read.
- **Global settings:** Use `OEGlobalsBag` (extends Symfony `ParameterBag`) instead
  of `$GLOBALS`. Prefer typed getters over `get()` + cast:
  - `getString($key)` instead of `(string) get($key)`
  - `getInt($key)` instead of `(int) get($key)`
  - `getBoolean($key)` instead of `(bool) get($key)`
  - `getArray($key)` instead of `(array) get($key)`
  - `getKernel()` for the Kernel instance
  - Check the parent class for more: `getAlpha()`, `getAlnum()`, `getDigits()`, `getEnum()`

### Strict Typing

Every new PHP file starts with `declare(strict_types=1)`. When the calling
file does not declare it, PHP silently coerces scalar arguments to the
declared type: `true` becomes `1` for an `int` parameter and `"1e3"` becomes
`1000`, hiding bugs that surface later as data corruption.
`RequireStrictTypesRule` enforces this, with the older files in its baseline.

Don't add the declaration to an existing file as part of an unrelated change.
It changes how every call in that file coerces scalars, so it is a behavior
change of its own; see
[RequireStrictTypesRule](.phpstan/README.md#requirestricttypesrule).

Every property, parameter, and return type should have a native type
declaration. Reserve PHPDoc types for information native types cannot express
(generics, array shapes, type narrowing).

### Type System

- **Nullable types:** Use `?Type` for nullable. Use `Type|null` only in unions
  with three or more members.
- **Avoid `mixed`:** Enumerate types explicitly. Reserve `mixed` for genuinely
  polymorphic code and narrow it immediately via type checks.
- **Enums over constants:** Use enums for any value drawn from a closed set.
  Prefer unit enums (no backing type) for purely runtime state. Use backed enums
  only when the value is persisted to a database, serialized to JSON, or
  exchanged with an external system.
- **Return types:** Use `void` for side-effect-only methods, `never` for methods
  that always throw or exit, `self` for factories on `final` classes, `static`
  for factories on non-final classes.

### Immutability

- Use `readonly` classes or `readonly` properties for value objects, DTOs, and
  configuration. Mutable state should be the exception.
- `final` on value objects to prevent mutable subclasses.
- `DateTimeImmutable` over `DateTime` — always.
- Wither methods (return a new instance) over setters on value objects.

### Domain Primitives

Wrap primitive values in typed classes when the primitive could be confused with
another primitive of the same PHP type. This prevents argument transposition
bugs that are invisible to PHP's type system:

```php
final readonly class PatientId
{
    public function __construct(public int $value)
    {
        if ($value <= 0) {
            throw new \DomainException('Patient ID must be positive');
        }
    }
}
```

Use for: IDs that could be confused (`PatientId` vs `EncounterId`), strings with
semantic meaning (`Email`, `Npi`), numbers with constraints or units (`Money`).

### Parse, Don't Validate

At system boundaries (controllers, CLI handlers, message consumers), parse raw
input into typed objects immediately. After parsing, the rest of the code works
with types that guarantee their own validity — no re-validation downstream.

### Exhaustive Matching

Use `match` on enums without a `default` branch. PHPStan verifies that every
case is handled. Adding a `default` silently absorbs new cases and suppresses
the exhaustiveness check.

### Error Handling and Logging

**PSR-3 logging context:** Never concatenate or interpolate variables into log
messages. Use PSR-3 context arrays:

```php
// Bad
$this->logger->error("Failed for {$phone}: " . $e->getMessage());

// Good
$this->logger->error('Failed to send message', [
    'phone' => $phone,
    'exception' => $e,
]);
```

**A catch that could catch an `\Error` or `\ErrorException` must end with a
`throw`.** This covers `\Throwable`, `\Error` and its subclasses (`\TypeError`,
...), `\ErrorException`, and `\Exception` (a parent of `\ErrorException`). An
`\Error` is a defect, not a failure to recover from. Catch `\Throwable` to log or
wrap and then rethrow. To recover without rethrowing, name the exception types
you mean, such as `Doctrine\DBAL\Exception` or `\RuntimeException`. A
`\LogicException` is a coding error too, so don't swallow it either.
`ForbiddenCatchTypeRule` enforces the `throw`; the `\LogicException` part is
checked in review.

**Tell the user when clinical data is skipped.** If a write drops data it can't
store (a code system with no code type, an unmapped unit), log it and also say so
where the user who saved it will see it. A log line alone looks like a bug.

**Let exceptions propagate.** Only catch when the caller can meaningfully
recover. Do not catch-log-continue — it hides failures from callers.

**Telling listeners about a committed write.** Dispatch the event after the
outermost commit, through `OpenEMR\Events\FailOpenEventDispatch`. It calls each
listener on its own, logs a listener's `\RuntimeException` with the listener's
name, and returns the failures, so the caller can report the write as saved
with a listener's failure instead of failed. A `\LogicException` or `\Error`
from a listener still propagates. It throws a `\LogicException` if a
transaction is open, because the write may not commit.

**Never expose `$e->getMessage()` in user-facing output.** Exception messages
may contain internal details (SQL, file paths). Log the exception and return a
generic message to the user.

**Exception chaining:** When wrapping an exception, use a generic message
describing the failed operation. The original exception is accessible via
`->getPrevious()` — do not embed its message in the wrapper.

### Dependency Injection

Inject all dependencies through the constructor. Never use `new` for
service-layer objects inside business logic, never call static service locators,
and never reach into global state (`$GLOBALS`, `$_SESSION`, `$_GET`, etc.) for
dependencies.

- **Interface-based dependencies** for cross-boundary code. Use concrete types
  for internal collaborators where a single-implementation interface adds no
  value.
- **PSR-11 containers:** Wire in configuration, not in business logic. Business
  logic classes should never know the container exists.
- **Clock injection (PSR-20):** Inject `ClockInterface` instead of calling
  `new \DateTimeImmutable()` or `time()` directly. This makes time-dependent
  code deterministically testable.
- **No direct superglobal access** in application code. Use the Symfony
  `Request` object, framework session abstractions, and container-provided
  configuration. In legacy code where this is unavoidable, confine superglobal
  reads to the outermost entry point and parse into typed objects immediately.

### Request Input

Read request input through the Symfony `Request` object. Each superglobal maps
to its own bag, and the `InputBag` getters return honest scalar types.

| Superglobal | Request accessor |
|-------------|------------------|
| `$_GET` | `$request->query` |
| `$_POST` | `$request->request` |
| `$_COOKIE` | `$request->cookies` |
| `$_FILES` | `$request->files` |
| `$_SERVER` | `$request->server`, or a named accessor |
| `$_REQUEST` | **no equivalent — pick a source, see below** |

```php
$request->query->getString('name');
$request->request->getInt('id');
$request->query->getBoolean('flag');
$request->request->all('items');          // arrays
$request->files->get('upload');
$request->server->getString('SERVER_NAME');
$request->headers->get('Content-Type');   // headers, not the raw server bag
$request->isMethod('POST');               // prefer named accessors where they exist
```

Check the request method with `$request->isMethod('POST')` or `getMethod()`.
Neither can be spoofed: `src/Common/Http/disable_method_override.php`, which
Composer autoloads, makes Symfony ignore the `X-HTTP-Method-Override` header.
New code has no need for `getRealMethod()`. Never enable overrides, whether
with `Request::setAllowedHttpMethodOverride()` or
`Request::enableHttpMethodParameterOverride()`.

Release branches without that file still honor the header. When you backport
code to one, use `getRealMethod()` where a CSRF check or a POST-only guard
depends on the method the client really sent. Leave REST routing and its
permission checks on `getMethod()`: both must see the same method, or a request
routed as a DELETE could be checked for create permission. Don't backport the
file itself to a release that sites update without running Composer, because
their autoloader won't load it. The file's docblock says what to do instead.

Symfony deliberately keeps query and body data separate and has no merged
`$_REQUEST` bag. Converting a `$_REQUEST` read therefore requires deciding
which source the value actually comes from and reading that bag directly —
`$request->query` or `$request->request`. This is not mechanical: which
superglobals `$_REQUEST` contains, and in what precedence, depends on the
`request_order` ini setting, so the existing behavior has to be checked per
call site rather than assumed. (`Request::get()` does search attributes, then
query, then body — but it is **deprecated as of Symfony 7.4** precisely because
it hides that ambiguity. Do not reach for it to paper over the conversion.)

Classes take a `Request` through the constructor — see `src/Patient/Cards/`
for the shape. Procedural entry points that have nowhere to inject call
`OpenEMR\Common\Http\CurrentRequest::get()`, which returns the one request
object for the process. `CurrentRequest` is a transitional seam for legacy
scripts, not a target architecture; do not call it from a class that could
accept a constructor parameter instead.

**Do not use `filter_input()`.** It reaches only four of the six superglobals
(`INPUT_GET`, `INPUT_POST`, `INPUT_COOKIE`, `INPUT_SERVER` — there is no
`INPUT_REQUEST` and no `$_FILES` equivalent), it addresses only top-level keys,
and reading an array out of it requires an explicit `FILTER_REQUIRE_ARRAY` flag
that is easy to omit — without it, an array input silently returns `false`.

Its return type is the deeper problem. It is `mixed`, and what you actually get
back depends on the filter you passed: a `string` by default, an `int` or
`float` or `bool` from a validation filter, an array with `FILTER_REQUIRE_ARRAY`.
Failure is signalled in-band by sentinel values rather than by type — `false`
for "filter failed", `null` for "not set", and `FILTER_NULL_ON_FAILURE`
*reverses* those two. So the caller has to know which filter was used before it
can tell a rejected value from an absent one.

Neither shorthand is safe as a fallback: `??` catches only `null` and lets
`false` through as a value, while `?:` swallows legitimate falsy input such as
`'0'`, `0`, and `''`. Correct handling requires an explicit `=== false` /
`=== null` check, or a type check matching the chosen filter, at every call
site. The `InputBag` getters have none of this: `getInt()` returns `int`,
`getString()` returns `string`, and a missing key yields the declared default
rather than a sentinel.

Existing `filter_input()` calls are legacy to be converted, not a pattern to
copy. `ForbiddenFunctionsRule` flags `filter_input()`, `filter_input_array()`
and `filter_has_var()` as `openemr.forbiddenFilterInput`.

### Null Safety

- **Early returns:** Flatten null checks with early returns rather than nesting.
- **Null coalescing:** `??` for defaults, `??=` for lazy initialization.
- **Null-safe operator:** `?->` for optional chaining, but no more than two
  levels deep.
- **Never suppress nullable warnings.** If PHPStan says a value might be null,
  handle the null case explicitly. Do not add `@var` casts or `@phpstan-ignore`
  comments to silence it.

### Static Analysis (PHPStan)

PHPStan runs at level 10 (`max`). Key principles:

- **Fix at the source, not the sink.** When PHPStan reports a type error, trace
  it back to where the wrong type was introduced. Do not suppress at the point
  where it manifests. If your change wraps a call to a method in this codebase
  in `is_string()`, `trim()`, a cast, or `?? ''` because the method has no
  native return type, or returns a value its callers should never get, you are
  at the sink: give the method a native return type, fix the value there, and
  update its callers in the same change. This comes before keeping the diff
  small. The out-of-scope rule under "Avoid baselines" limits baseline cleanup;
  it does not decide where a fix belongs. A method whose native type is already
  right is not a sink: when it returns `?string` and `null` means "not found",
  handle that case at the call.
- **Avoid `false`-on-error functions.** Many PHP functions signal failure by
  returning `false` instead of throwing: `json_encode()`, `preg_split()`,
  `file_get_contents()`, `fopen()`, and others. Don't call them directly. Use a
  library with honest types instead: Symfony's `Filesystem` or Flysystem for
  files, `Composer\Pcre\Preg` for regular expressions (`ForbiddenFunctionsRule`
  flags the `preg_*` functions), and the `Request` object's input bags for
  request data. When no
  library fits, call the function only inside a small wrapper in `src/` that
  returns the success type and throws on failure, as
  `OpenEMR\Common\Utils\Json` does for `json_encode()` and `json_decode()`.
  Use or extend an existing wrapper before writing a new one.
- **Narrow, don't cast.** When a value is `mixed` or a union type, narrow with
  `is_string()`, `instanceof`, etc. — do not cast with `(string)`, `(int)`.
  Casts silently coerce invalid data.
- **Avoid inline `@var` casts.** Each one should prompt the question: why does
  the type not match, and can the source be fixed?
- **Avoid baselines.** Never add new baseline entries — fix the underlying type
  error. When you change a line that has baseline entries, fix those errors and
  lower the baseline counts in the same change by running
  `composer phpstan-baseline`. Editing the baseline files by hand makes CI much
  more likely to fail, because the PHPStan check fails when they differ from what
  that command generates. The command also records any new errors, so check that
  the diff adds none. Entries on lines you didn't
  change are out of scope, so a one-line fix in a large legacy file stays one
  line instead of becoming a cleanup of hundreds of entries. The baseline
  records errors by file and message, not by line, so to find the ones on your
  lines, temporarily replace `.phpstan/baseline/loader.php` with
  `<?php return [];`, run `composer phpstan -- --error-format=json`, keep the
  errors on lines your diff changes, and restore the file.
  A change made entirely by a tool, such as a Rector rule, a php-cs-fixer
  fixer or `composer phpcbf`, doesn't have to fix the baseline errors on the
  lines it touches: re-indenting or re-spacing a line does not make its errors
  part of the change. Such a change still must not add baseline entries.
- **Array typing progression** (worst to best): bare `array` → `array<K, V>` →
  `list<T>` → `non-empty-list<T>` → array shape → `@phpstan-type` alias → DTO.
  Convert shapes to DTOs when they exceed 3-4 keys or appear in multiple places.
- **Always run on the full codebase** and filter output for changed files. Never
  run on a subset — PHPStan's type inference depends on full-codebase context.

### Authorization Modeling

When an operation requires authorization, type the principal — do not pass
authorization context as strings or bare integers:

```php
// Bad
function approveOrder(int $userId, int $orderId): void {}

// Good
function approveOrder(ClinicalUser $approver, OrderId $orderId): void {}
```

When an operation is scoped to a facility or tenant, encode that scope in the
type (e.g., a scoped repository) rather than relying on runtime checks scattered
through the codebase.

## Clinical Changes

Keep a change to what clinical information people see, enter, exchange, or act on
out of a pull request that fixes other bugs or refactors. Clinical changes wait
for a medical informatics reviewer, and a mixed pull request makes everything in
it wait too. See
[Keep Clinical Changes Separate](CONTRIBUTING.md#keep-clinical-changes-separate).

## Commit Messages

Follow [Conventional Commits](https://www.conventionalcommits.org/):

```
<type>(<scope>): <description>
```

**Types:** feat, fix, docs, style, refactor, perf, test, build, ci, chore, revert

**Examples:**
- `feat(api): add PATCH support for patient resource`
- `fix(calendar): correct date parsing for recurring events`
- `chore(deps): bump monolog/monolog to 3.10.0`

### Breaking Changes

A change to a public constructor or method signature that existing callers can
hit (a new required parameter, a reordered or removed one) is a breaking change,
even if every in-tree caller is updated. Modules and site code may call it. So is
any new parameter, even an optional one, on a method that existing classes
override or implement.

- Add `!` after the type or scope: `feat(questionnaire)!: ...`.
- Open the PR description with a **Breaking changes** section: the old and new
  signatures, who is affected, and the fix for their code.
- The release notes pick this up. `ChangelogGenerator` lists a `!` PR under
  **Breaking Changes**, linked to the PR, so readers find the details in the
  PR's Breaking changes section.

### AI Assistance Trailer

Add a trailer naming the model to every commit AI helped make, including docs
and deletions: `Generated-By` only if the AI made every change in the commit,
`Assisted-By` if a person made any. You may add the harness (the agent tool or
environment, such as Claude Code, Codex, or Copilot) in parentheses after the
model.

```bash
git commit --trailer "Generated-By: Claude Opus 4.5 (Claude Code)" -m "fix(calendar): correct date parsing"
```

## Service Layer Pattern

New services should extend `BaseService`:

```php
namespace OpenEMR\Services;

class ExampleService extends BaseService
{
    public const TABLE_NAME = "table_name";

    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }
}
```

## Module/Core Boundaries

Dependencies point one way: a module reaches core by subscribing to an event,
and core reaches a module by dispatching one.

- **Core must not name a class from a module's namespace.** A module namespace
  (`OpenEMR\Modules\...`, or a vendor-prefixed variant such as
  `Acme\OpenEMR\Modules\...`) must not appear in a `use` statement, a type
  declaration, or a static call under `src/`, `library/`, `templates/`, or
  `interface/` outside `interface/modules/`. Some modules ship in-tree under
  `interface/modules/custom_modules/` and others arrive through Composer, so a
  name that resolves in a development checkout is not guaranteed to resolve in
  a given deployment — and a bundled module can still be removed or disabled.
  Wrapping the reference in an "is this module installed" check does not fix
  it: core's source still names a symbol it does not own, which is what static
  analysis, `composer-require-checker`, and the test suite see. A probe that
  assembles the class name as a string and passes it to `class_exists()` is
  the exception, because no analyzer resolves a string as a dependency.
- **Core robustness fixes must not be gated on a module being present.** If
  core has a bug (null handling, escaping, error paths), fix it
  unconditionally — the fix must hold whether or not any module is installed.
- **Module-specific UI belongs in the module,** emitted via events
  (`MenuEvent`, `RenderEvent`, `EncounterMenuEvent`) or module controllers,
  not hardcoded into a core template behind a module check.

When core needs a value only a module can supply, dispatch an event that
carries the inputs, let listeners contribute, and use whatever came back.
`OpenEMR\Events\Core\StyleFilterEvent` is the shape: core constructs the event
with its inputs, listeners fill an accumulator, core uses the result. With no
listener subscribed the accumulator is empty and core behaves exactly as it
does without the module, which is also how to verify the seam — exercise it
both ways and diff. Give the event a slot per insertion point rather than one
trailing slot; code with early-exit paths cannot express "contribute before
the first return" with a single append.

`library/dated_reminder_functions.php` predates this rule and imports
`OpenEMR\Modules\FaxSMS\Controller\AppDispatch` directly. Treat it as
something to migrate to an event, not as precedent.

## File Headers

When modifying PHP files, ensure proper docblock:

```php
/**
 * Brief description
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Your Name <your@email.com>
 * @copyright Copyright (c) YEAR Your Name or Organization
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
```

Preserve existing authors/copyrights when editing files.

Name a real author and copyright holder: a person, an organization, or both.
Don't write a collective placeholder such as `OpenEMR Contributors`. It names
no one, so it records neither who wrote the file nor who holds its copyright.
If you can't name one, leave that `@author` or `@copyright` line out.

The `License Headers` check and its pre-commit hook run
`php bin/console --skip-globals openemr:license-headers` on every PHP, JS,
CSS, SCSS, and Twig file a change touches. Each needs a `@license` tag whose
value `.license-headers.yaml` allows for its path; JS, CSS, and SCSS use the
same `/** */` header, and Twig uses `{# #}`. Third-party and generated code is
exempt there instead: never add a GPL tag to code the project does not own.

The same check requires every copyright notice in the header to read
`@copyright Copyright (c) <years> <holder>`, one tag per line. Add `--fix` to
the command to rewrite other forms, such as an untagged `Copyright (C) ...`
line; it keeps the years and holder as written. A `@copyright` tag that holds a
statement instead of a notice, such as a public-domain note, is left as written.
So are notices that may belong to someone else: the check skips a header whose
`@license` is missing or not the standard one, and an untagged notice quoted
inside prose, such as a BSD notice kept with ported code. An untagged line
counts as a header credit only when it starts its comment or follows a blank
line, a tag, or another copyright line.

The `Dependency Licenses` check covers the Composer and npm packages OpenEMR
ships. Each needs a GPL-3.0-compatible license that `.licensed.yml` allows. See
[`tools/licensed/README.md`](tools/licensed/README.md) before you add a
dependency or when the check fails.

## Common Gotchas

- Multiple template engines: check extension (.twig, .html, .php)
- Event system uses Symfony EventDispatcher
- **Bind-mount permissions / HOST_UID:** openemr-cmd auto-exports
  `HOST_UID`/`HOST_GID` on every `up`/`worktree up`, and the in-container
  apache user adopts your host uid via the entrypoint. Bind-mounted files
  apache writes are host-owned, so host-side edits (incl. `git commit`)
  work regardless of your host uid. Use openemr-cmd consistently —
  bypassing it skips the export and leaves apache at uid=1000, the
  usual cause when `EACCES` shows up on bind-mount edits.
- **Pre-commit hooks:** Install with `openemr-cmd prek-install` (alias `pi`).
  This writes git hooks that route through the running openemr container, so
  `git commit` validates against the project's full `.pre-commit-config.yaml`
  suite (phpstan, rector, phpcs, codespell, actionlint, hadolint, and more)
  without requiring PHP, Node, Python, codespell, actionlint, or hadolint on
  the host. Manual passthrough is `openemr-cmd prek run [args...]` (use
  `--all-files` for a whole-codebase check before pushing). See
  CONTRIBUTING.md's "Pre-commit hooks for the docker dev environment"
  section (Advanced Use item 2) for the full workflow.
  If you maintain a full host PHP/Composer/Python toolchain instead, use
  `prek install` (or `pre-commit install` if prek is unavailable) for hooks
  that run directly on the host; `prek run --all-files` is the manual form.
- Custom PHPStan rules in `tests/PHPStan/Rules/` enforce project conventions
  (forbidden globals, forbidden direct instantiations, namespace rules, etc.)
- Commit messages are validated against Conventional Commits format in CI

## Key Documentation

- `CONTRIBUTING.md` - Contributing guidelines
- `API_README.md` - REST API docs
- `FHIR_README.md` - FHIR implementation
- `tests/Tests/README.md` - Testing guide
- `docs/pr-shepherding/` - Reviewing a batch of open PRs on a chosen subject (area, author, milestone)
- `docs/maintainer-playbook/` - Recurring maintainer-side tasks on a predictable cadence (PHP/Alpine drops+adds, etc.)
