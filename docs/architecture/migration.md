# Migration strategy — the strangler fig

Part of the [OpenEMR architecture docs](README.md).

We do not rewrite. We strangle the legacy code gradually, and the Care Plan form is the
pattern to copy:

- `interface/forms/care_plan/new.php` — thin entry point (the shim)
- `src/Controllers/Interface/Forms/CarePlan/CarePlanController.php` — the controller
- `src/Services/Forms/CarePlanFormService.php` — the service
- `interface/forms/care_plan/templates/*.html.twig` — the presentation

> **Note on the directory freeze.** The Care Plan templates live under `interface/` because
> they predate the freeze on `interface/`, `portal/` and `library/` (see "Where migrated code
> lands" below). They are fine as a *reference for the shim/controller/service split*, but new
> markup goes under `templates/<area>/`, not under `interface/`.

---

## The thin entry point

A legacy `interface/.../new.php` becomes a shim that bootstraps the environment, builds
the controller with its dependencies, and delegates. Everything it used to do inline now
lives in typed classes. From `interface/forms/care_plan/new.php` (abbreviated — the real file
also carries the `use` imports, the `$globalsBag` setup (`$globalsBag = OEGlobalsBag::getInstance()`,
`$srcdir = $globalsBag->getSrcDir()`) that the lines below rely on, and the `options.inc.php`
include the controller needs):

```php
require_once(__DIR__ . "/../../globals.php");   // legacy bootstrap stays, for now

$formService  = new FormService();
$twigContainer = new TwigContainer(__DIR__ . '/../../', $globalsBag->getKernel());

$controller = new CarePlanController(
    new CarePlanFormService($formService),
    $formService,
    $twigContainer->getTwig(),
    SessionWrapperFactory::getInstance()->getActiveSession(),
    ServiceContainer::getLogger(),
    $globalsBag->getString('rootdir'),
    $globalsBag->getWebRoot(),
    $globalsBag->getString('v_js_includes'),
);

$controller->newAction(CurrentRequest::get())->send();
```

The file is still the URL target, but it holds no logic — it is wiring. `CurrentRequest::get()`
is the transitional seam that gives procedural entry points the one Symfony `Request`
object without a full router (`AGENTS.md` → Request Input).

> **Where this is heading (not codified yet).** Once the remaining blockers to fully
> leveraging the DI container are cleared (multisite and non-root deployments are the known
> ones), the shim collapses to roughly three lines — resolve the controller from the
> container and send its response:
>
> ```php
> $container  = require path_to_bootstrap;
> $controller = $container->get(CarePlanController::class);
> $controller->newAction(CurrentRequest::get())->send();
> ```
>
> Until those blockers are resolved this is a direction, not a required pattern — keep writing
> the explicit wiring above for now. The multi-site half of the blocker — request-scoped
> tenant resolution on the front controller, credentials out of `sqlconf.php`, hub admin on
> modern routes — is proposed in [multi-site.md](multi-site.md).

---

## The migration recipe

For a legacy page or helper:

1. **Identify the seams.** Separate, in your head, the three concerns tangled in the file:
   input handling, business logic + SQL, and HTML output.
2. **Extract the logic + SQL into a service** under `src/Services/` (extend `BaseService`
   if table-backed). Add unit tests against it — this is the payoff that makes the rest
   safe.
3. **Extract the HTML into a Twig template.** Move derived-value computation up into the
   controller; the template only formats.
4. **Create a controller** under `src/Controllers/…` that parses the `Request`, calls the
   service, and renders the template to a `Response`.
5. **Reduce the original `.php` file to a thin entry point** that builds the controller and
   delegates (see above).
6. **Verify the seam both ways** where modules are involved — exercise with and without
   the module and diff (`AGENTS.md` → Module/Core Boundaries).

Each step is independently shippable. A half-migrated feature (service extracted, entry
point not yet thinned) is still an improvement and still passes CI.

---

## Where migrated code lands

| Moving out of         | Lands in                          | As |
|-----------------------|-----------------------------------|----|
| `library/*.inc.php` helper | `src/Services/…` or `src/Common/…` | A class with injected deps |
| `interface/.../x.php` logic | `src/Services/…`             | A service method, unit-tested |
| `interface/.../x.php` HTML  | `templates/<area>/*.html.twig` | A Twig template |
| `interface/.../x.php` input/dispatch | `src/Controllers/…`      | A controller action returning `Response` |

> **`interface/`, `portal/` and `library/` are frozen directories** (CONTRIBUTING → *Where
> New Code Goes*, since #14850). The `legacy-directories` CI gate
> (`.github/workflows/legacy-directories.yml`) fails any PR that adds a `.php`/`.inc` file
> under them — or any `.tpl` anywhere — unless an admin approves it. So extracted markup goes
> under `templates/<area>/`, not a new `interface/.../templates/` directory, and new logic
> goes in `src/`. The gate does not block a new `.twig` under `interface/`, but CONTRIBUTING
> still puts new markup outside the frozen trees. Thinning an *existing* legacy file in place
> is fine — the gate only triggers on *new* files.

`library/` is a *legacy* home, not a modern one — new helpers do not go there; they go in
`src/` as services. `library/dated_reminder_functions.php` (which imports a module class
directly) is explicitly called out in `AGENTS.md` as something to migrate, not to imitate.

---

## Deprecating and retiring legacy functions

Most of `library/` is procedural functions called from thousands of places. You cannot move
the logic into a service *and* fix every caller in one change — so you decouple the two
steps with a **facade** and a **deprecation clock.**

**Step 1 — convert the function into a facade over a service.** Move the real logic into a
`src/Services/` (or `src/Common/`) class, then leave the original procedural function in
place as a thin, behavior-preserving wrapper that delegates to the service and emits a
deprecation notice. The function keeps its exact signature and return shape, so every
existing caller keeps working unchanged:

```php
/**
 * @deprecated since 7.0.3; use OpenEMR\Services\Foo\FooService::doThing().
 *             Scheduled for removal no earlier than 7.2.0 — migrate callers.
 */
function legacy_do_thing(int $pid, string $type): array
{
    \OpenEMR\BC\Deprecation::emit('legacy_do_thing() is deprecated; use FooService::doThing().');
    return (new \OpenEMR\Services\Foo\FooService())->doThing($pid, $type);
}
```

- **Use the project's deprecation mechanism**, `OpenEMR\BC\Deprecation::emit()`, not a bare
  `trigger_error`. It is runtime-configurable: `DeprecationMode::Warning` logs an
  `E_USER_DEPRECATED`, while `DeprecationMode::Error` *throws* — turning an overlooked
  deprecated call into an immediate, visible failure. On PHP 8.4+ the native `#[\Deprecated]`
  attribute is an option too, but `Deprecation::emit()` is the portable path today and can be
  placed on specific branches, not just whole symbols.

  > **Caveat — the mode is not uniform, and it bites the facade promise.** The two bootstraps
  > set the mode differently: `interface/globals.php` uses `Warning` **unless**
  > `OPENEMR_DEPRECATION_MODE=error` is set (so legacy-routed requests *log* by default, and a
  > facade keeps every caller working), **but `public/index.php` unconditionally sets
  > `DeprecationMode::Error`** (`public/index.php:25`). So a request served through the **front
  > controller** — the architecture these docs recommend ([front-controller.md](front-controller.md))
  > — currently **throws** on a deprecated call rather than logging, which breaks the "every
  > existing caller keeps working unchanged" promise of the facade step. This is tracked as
  > **[openemr/openemr#15217](https://github.com/openemr/openemr/issues/15217)**: the intended
  > resolution is for `public/index.php` to **log in production and throw only in
  > development/test** (honoring `OPENEMR_DEPRECATION_MODE`, as `interface/globals.php` does).
  > Until that lands, treat front-controller deprecation behavior as an open issue, not settled
  > guidance.
- **Always pair the runtime notice with a `@deprecated` docblock** that names the
  replacement *and* the earliest removal version, so the migration path and the clock are
  discoverable from the source and from IDE tooling.
- The facade is **transitional legacy glue**, so constructing the service directly
  (`new FooService()`) inside it is the pragmatic shim — *not* a pattern for new code, which
  injects dependencies (`AGENTS.md` → Dependency Injection). The facade must not add behavior —
  it exists only to redirect callers to the service and
  to announce its own obsolescence. All new work (new callers, bug fixes to the logic) goes
  through the service directly.

**Step 2 — migrate the callers off the facade.** With the logic now in a service, work
through the call sites (frequently other `library/` and `interface/` files) and repoint
them at the service, as part of the normal strangler work (the recipe above). Each migrated
caller is independently shippable.

**Step 3 — remove the facade, then the file.** Once the last caller of a deprecated function
is gone, the facade can be deleted. When every function in a legacy `library/` file has been
retired this way, the file itself is removed.

### When a facade doesn't fit

Two kinds of legacy function can't become a behavior-preserving facade:

- **The replacement deliberately behaves differently.** When the old behavior is the bug (the
  function picks the wrong row, or reads a date wrong), a facade over the new logic changes
  every caller at once with no review of what each one shows, and a facade over the old logic
  moves code you mean to delete into `src/`.
- **The signature can't be kept.** A parameter a service can't sensibly take, such as a raw
  SQL column list, can't be passed through.

For these, swap steps 1 and 2: move the callers to the replacement first, each change saying
what it changes for its screen, then deprecate the function where it is, with the
`@deprecated` docblock (the replacement, the reason, the earliest removal) and
`Deprecation::emit()`. The front-controller caveat above applies. The function keeps its old
behavior until it is removed; it does not delegate to the replacement. Step 3 is unchanged.

`getInsuranceDataByDate()` went this way: the screens that called it moved to the coverage
service's rule, `PoliciesOnDay` over `InsuranceService` (#16572), and then it was deprecated
in place.

### Removal policy and versioning

> **Status: proposed, not yet ratified.** The specific window below (one-to-two `Y` releases)
> and the SemVer trade-off are a *proposed* policy put forward with these docs, not a decision
> the maintainers have formally adopted and published. Treat it as a direction under review —
> like the portal core-module plan in [portal.md](portal.md) — until a maintainer decision is
> linked here. The underlying principle (deprecate with a facade, give consumers a published
> runway, remove only after it elapses) is what to rely on; the exact number of releases may
> change when the policy is settled.

Removal is gated on **both** conditions, not just one:

1. **Zero remaining callers** in the codebase (and no reasonable expectation of external
   consumers still depending on it — see below).
2. **A deprecation window of at least one to two `Y` releases** on our `X.Y.Z` version
   cycle has elapsed since the symbol was deprecated. A function deprecated in `X.Y` is not
   removed before `X.(Y+1)` at the earliest, and preferably `X.(Y+2)`.

> **This deliberately breaks strict semantic versioning.** Under SemVer, removing a public
> function is a breaking change that mandates a major (`X`) bump; we instead retire
> deprecated symbols across minor (`Y`) releases. We accept that trade-off for
> **certification reasons** — our release cadence is constrained by certification cycles
> rather than by SemVer. The one-to-two-`Y`-release window is the compensating guarantee: it
> gives downstream consumers a predictable, published runway to migrate.

**Consumers and module authors must plan accordingly.** Anyone writing against OpenEMR's
procedural library functions — in-tree modules, third-party modules, downstream forks —
should:

- Treat any symbol carrying a `@deprecated`/`Deprecation::emit()` marker as already on its
  way out, and migrate to the named service replacement at the next opportunity rather than
  waiting for the removal release.
- Run their test/dev environments in `DeprecationMode::Error` so deprecated calls surface
  immediately instead of silently logging.
- Track the removal version named in the `@deprecated` tag and budget the migration within
  that one-to-two-`Y`-release window.

Writers of *new* code should never introduce a caller of an already-deprecated function; a
new call site resets no clocks and simply creates more migration debt.
