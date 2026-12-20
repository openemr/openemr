# Multi-site and tenant isolation

Part of the [OpenEMR architecture docs](README.md).

> **Status: proposed, not yet ratified.** This document is the **technical architecture
> companion** to the decision proposal
> [multi-site-preservation-proposal.md](multi-site-preservation-proposal.md).
> It details how to *preserve tenant-isolation outcomes* while making multi-site safe with
> the DI container and front controller, secret-free on-disk DB config, and a possible
> future single-database multi-tenant path. Treat the **principles** as the durable part;
> concrete class and route names are illustrative until maintainers adopt the work.
>
> **Start here for ratification:** [multi-site-preservation-proposal.md](multi-site-preservation-proposal.md)
> (decision requested, executive summary, master roadmap, checklist). **Stay here for
> engineering depth** (DI, FC entry, TenantResolver, globals strangler, security catalog).
> **Close-out:** [§13 Final summary and implementation roadmap](#13-final-summary-and-implementation-roadmap).
>
> **Audience:** OpenEMR core maintainers and contributors. This is a **docs / architecture**
> proposal (Phase 0). It does not change runtime behavior by itself.
>
> **Community alignment.** Feedback on the OpenEMR forum thread
> [*Saving Multi-Site from deprecation*](https://community.open-emr.org/t/saving-multi-site-from-deprecation/27299)
> (Jerry Padgett / @sjpadgett, Mandar Sahasrabuddhe / @mandar_kovid, and others) and related
> GitHub issues (#11387, #15359, #14359, #15423, #11370) shaped the diagnosis and phase order
> below: **keep multi-site, but not as it is today**; fix **one shared site resolver** and
> **tests first**; credentials and authenticated hub next; single-DB later.
>
> **Not a port of product forks.** Field deployments that already ship authenticated multi-site
> admin UIs are *evidence that operators need a hub*, not a reference implementation to copy
> into core. New core work should land against `public/index.php`, DI (`bootstrap.php` /
> `config/`), and `src/` — not by importing external trees.

---

## 1. Why this document exists

OpenEMR multi-site is long-standing production practice: one install tree, many
`sites/<site_id>/` directories, each with its own database credentials file (`sqlconf.php`),
documents tree, and crypto / OAuth key material. It is also listed among the known
**blockers** to fully leveraging the DI container — see [migration.md](migration.md)
("multisite and non-root deployments are the known ones"). Deprecation has been discussed
in the context of modernization and containers
([RFC / discussion #11387](https://github.com/openemr/openemr/issues/11387)).

Two pressures pull in opposite directions:

1. **Operators** need strong tenant isolation (data, keys, documents, sessions, upgrades) and
   a safe way to run many clinics from **one code tree** (one upgrade / patch set). Replacing
   that with one container per clinic multiplies moving parts on modest servers — work that
   does not disappear if multi-site is removed; it moves to the operators least able to absorb
   it.
2. **Core engineering** is moving toward a single front controller (`public/index.php`),
   PSR-11 wiring (`bootstrap.php` / `config/`), and less global state. Today the DI path only
   partially understands multi-site (`config/env.php` notes that `OPENEMR_SITE` works for CLI,
   "not actual multi-site").

Without an explicit architecture decision, multi-site risks being treated as legacy baggage
to delete, or frozen as unauthenticated hub tooling plus clear-text passwords in every site
directory. This proposal **defends the isolation outcomes**, not every historical mechanism.

**Telemetry before deprecation:** how many deployments use multi-site is still poorly known.
The telemetry request ([#11370](https://github.com/openemr/openemr/issues/11370)) remains
open. Prefer usage data (and a failed or completed centralization attempt) before removing
the feature.

---

## 2. Problem statement

### 2.1 What multi-site is today (current master)

| Concern | Current mechanism (as of this writing) |
|---|---|
| Tenant identity | Directory under `sites/`; request `site` query and/or host; session `site_id`; API path segment via `SiteSetupListener` |
| DB credentials | Per-site `sites/<id>/sqlconf.php` with **clear-text** `$host`, `$port`, `$login`, `$pass`, `$dbase` |
| Install commit marker | `$config = 0` or `1` in that file (two-phase write in `Installer::write_configuration_file()`) |
| Connection options | `OpenEMR\BC\DatabaseConnectionOptions::forSite($siteDir)` — supports **host+port XOR unix socket**, SSL CA/client certs, password redaction in `__debugInfo` |
| Connection openers | `OpenEMR\BC\DatabaseConnectionFactory` — builds **ADODB**, **mysqli**, and **DBAL** from options (legacy path; `@deprecated` for new code). **Socket support is incomplete** on ADODB/mysqli (see §5.2.1) |
| Legacy DB singleton | `OpenEMR\BC\Database::instance()` — first use freezes a DBAL connection from `OE_SITE_DIR` via options + factory |
| Deprecated loader | `library/sqlconf.php` no longer loads settings; emits deprecation toward `DatabaseConnectionOptions::forSite()` |
| Documents / keys | Per-site under `sites/<id>/documents/` (CryptoGen drive keys, OAuth keypairs, patient files) |
| Hub UI | Root `admin.php`: **disabled unless** `OPENEMR_ADMIN_PHP_ENABLED=1`; when enabled it is **unauthenticated** and connects with clear-text passwords from each site's `sqlconf.php` |
| Provisioning gates | `setup.php` hardcodes `$allow_multisite_setup = false` and `$allow_cloning_setup = false`; operators must **edit the PHP file** to enable (documented as a security risk if left on) |
| DI / FC site binding | `OPENEMR_SITE` env defaulting to `default` in `config/env.php` (CLI-oriented FIXME) |
| Front controller | `public/index.php` + `FallbackRouter` exist but are **opt-in** (`.htaccess.example`); not the default deploy path |
| API site binding | `src/RestControllers/Subscriber/SiteSetupListener.php` resolves site from the first path segment and validates the `sites/<id>` directory |

### 2.2 Is the front controller really the problem?

**Short answer: no.** The common claim that "multi-site cannot work with a front controller"
overstates routing and understates DI.

- **`FallbackRouter`** resolves the legacy script and runs it. Legacy `globals.php` can still
  select the site the way it always has.
- **The real split** is that the **new DI container** obtains its site from a **process
  environment variable** (`OPENEMR_SITE`, default `default`) rather than from the request.
  New code can therefore open a **different tenant** than the legacy page that was just
  routed. That is one problem in a known place (`config/env.php`, `config/database.php`),
  not a fundamental incompatibility with `public/index.php`.
- Unifying multi-site detection is already on the Docker / modernization checklist
  ([#15359](https://github.com/openemr/openemr/issues/15359)) and is consistent with the
  direction in [#11387](https://github.com/openemr/openemr/issues/11387): **centralize site
  logic first**, whether or not deprecation is later chosen.

So: **front controller + multi-site are compatible** if tenant resolution is request-scoped
(and CLI-scoped) and bound into the container **before** services open the database. See
also [front-controller.md](front-controller.md).

### 2.3 Failures we must not keep

- **Clear-text DB passwords on disk** in every `sqlconf.php` (repo templates, backups, and
  mis-set permissions all leak credentials). Anyone who can read another site's
  `sqlconf.php` can reach that site's database even when DB users are separated.
- **Implicit site fallbacks** such as coalescing a missing session/request site to
  `'default'`. A wrong or missing site must **fail closed** — never silently attach a
  request to another tenant. (Single-tenant installs may omit `site` only when exactly one
  configured site exists — already the pattern in root `index.php`.) Fragile selection has
  caused real bugs (e.g. background services for other sites running against the default
  database until [#14359](https://github.com/openemr/openemr/pull/14359)).
- **Unauthenticated multi-site administration** that can list clinics, trigger setup links,
  or expose version/status once `admin.php` is enabled.
- **Provisioning gated only by editing source** (`$allow_multisite_setup` in `setup.php`).
  Creating another tenant is an **ops** action with blast radius; it belongs behind
  deployment policy (environment / secrets), not a one-off source edit and not a clinic
  Admin → Config toggle.
- **Process-global DB env that applies one database to every site** (see guard needed for
  work such as [#15423](https://github.com/openemr/openemr/issues/15423)): environment-based
  credentials must be **per-tenant** (or explicitly single-tenant-only), not "one
  `OPENEMR_DB_*` for the whole PHP process" on a multi-site install.
- **CLI / cron without an explicit site** when more than one site is configured — a worker
  must not guess `default`.
- **New multi-site surfaces as more root PHP scripts** outside the front-controller path
  the project is standardizing on ([front-controller.md](front-controller.md)).

### 2.4 Security honesty (shared process vs containers)

The **strongest** argument against multi-site is isolation: sites share the same PHP
runtime and often the same `sites/` tree, so a serious file-execution hole can reach more
than one practice. **Separate containers isolate better.** That fact is not denied here.

Hardening that **does** apply to multi-site today and under this proposal:

- **Database user per site**, granted only on that site's schema (least privilege; works
  today as deployment practice).
- **Passwords out of `sqlconf.php`** so a read of the sites directory is not a password dump.
- **One fail-closed site resolver** so requests and jobs cannot silently attach to the wrong
  tenant.
- **Authenticated hub** instead of unauthenticated `admin.php`.

If an operator needs **hard** isolation (hostile multi-tenant, untrusted code per clinic),
use **separate instances or containers**. Multi-site remains **operational multi-tenancy**
with hardened boundaries — not a claim of VM-grade isolation.

### 2.5 What we are *not* deciding here

- Whether every production deployment must run multi-site (single-site remains the default
  simple install).
- A full rewrite of `setup.php` in one PR.
- Mandating one cloud secret store (Vault, AWS Secrets Manager, Kubernetes secrets, Docker
  secrets are all valid *backends* behind one resolver interface).
- Implementing single-DB multi-tenant in the same track as the resolver, tests, credentials,
  and hub work.
- Forcing every site onto its own upgrade schedule (sites on one tree move together; a
  practice that needs an independent schedule should use a separate install).

---

## 3. Goals and non-goals

### Goals

1. **Preserve tenant isolation outcomes** for data, filesystem documents, encryption keys,
   OAuth material, and session binding — whether isolation is implemented today as "one
   database per site" or later as "one database, tenant-scoped rows."
2. **One site / tenant resolver** for web, API, portal, CLI, and container entrypoints, so
   multi-site stops being a permanent DI blocker in [migration.md](migration.md) and so
   legacy and new code cannot disagree on the active site.
3. **Remove secrets from site config files**: support **unix socket *or* TCP (including
   RDS / remote MySQL)**, with passwords supplied by **environment / secrets manager**, not
   written into `sqlconf.php`. Prefer **DB user per site** as documented ops practice.
4. **Keep a hub tenant** (`default`) as the administrative plane for cross-site ops that
   must exist (status, gated provisioning entry points) — with **real authentication**,
   without baking product-only features into core.
5. **Automated tests with at least two sites**, including paths through the front
   controller.
6. **Leave a migration path** to single-DB multi-tenancy (separate ADR) that does not
   require rewriting every clinical service, by isolating *tenant context* as an explicit
   type/boundary.

### Non-goals

- Porting external product admin dashboards, statement schedulers, or demo counters into
  core as-is.
- Requiring unix sockets in all environments (RDS and managed MySQL are TCP-only).
- Collapsing all sites into one database before the resolver, tests, credentials, and hub
  work land.
- Changing ONC / FHIR site URL shapes carelessly; API site segments stay intentional
  ([api.md](api.md), `OAuth2KeyConfig` per `OE_SITE_DIR`).
- Claiming multi-site matches container-per-site isolation.

---

## 4. Principles (durable)

### P1 — Isolation is a product requirement; mechanism can evolve

Call the durable unit a **tenant**. Today a tenant ≈ `sites/<site_id>/` + one schema. Later a
tenant might be a row-level discriminator in a shared schema. **Services and controllers must
depend on an explicit tenant context**, not on "whatever `globals.php` last set" and not on a
stale process-wide `OPENEMR_SITE` that disagrees with the request.

### P2 — Fail closed on tenant resolution

- Valid site IDs are discoverable (directory with config present, or a future registry).
- Missing / invalid / ambiguous site → hard error or controlled install redirect — **never**
  null-coalesce to `'default'` on session or request site for multi-tenant requests.
- Single-site installs may omit the query parameter only when exactly one tenant exists
  (root `index.php` already does this).
- **One resolver** is used by web, API, portal, CLI, and container entrypoints (names
  illustrative: `TenantResolver` / shared site detection service). No second ad-hoc path.

### P3 — Hub tenant is `default`

Cross-tenant administration (list sites, open gated setup, hub-only caches) runs in the
**`default` site context only**. Hub auth is against the default tenant's users / ACL. No
cross-wiring of a clinical session from tenant A into hub actions without hub
re-authentication. **`admin.php` must not remain an unauthenticated surface** when enabled.

### P4 — Provisioning is ops-gated

Creating or cloning a tenant is controlled by **deployment policy**, not by a globals UI
toggle and not by leaving edited PHP flags on forever.

**Today (upstream):** `$allow_multisite_setup` / `$allow_cloning_setup` in `setup.php`
(source edit).

**Target:** environment (or equivalent ops) flags, for example
`OPENEMR_ALLOW_MULTISITE_SETUP` and `OPENEMR_ALLOW_CLONING_SETUP`, default **off**. Exact
names are an implementation detail; the principle is "ops-controlled, default deny."

### P5 — Secrets never rest in site PHP config

On-disk site config may describe **non-secret connection shape** (dbname, user name, host
or socket path, SSL file *paths*). Passwords and runtime secret material resolve through a
**credentials resolver** backed by env and/or a secrets manager. `sqlconf.php` must stop
being a password store.

**Ops expectation:** one database user per site, limited to that site's database, whenever
the platform allows it.

**Env credentials must be tenant-aware:** a single process-global `OPENEMR_DB_PASSWORD` (or
similar) that silently applies to every site is unsafe on multi-site installs and must be
guarded or rejected (related: [#15423](https://github.com/openemr/openemr/issues/15423)).

### P6 — Transport is dual-mode: socket XOR TCP

`DatabaseConnectionOptions` already encodes: host+port together, **or** `unixSocket`, not
both. Keep that rule for co-located MariaDB/MySQL **and** require first-class TCP for RDS
and remote DB. One config model; two transports.

### P7 — Front controller is the preferred new web doorway (not the enemy)

New multi-site admin, setup continuation, and hub APIs register as **routes behind
`public/index.php`** (modern router ahead of `FallbackRouter`, per
[front-controller.md](front-controller.md)). Legacy `setup.php` / `admin.php` become
strangler shims or redirects, not permanent homes for new logic.

The front controller **routes**; the **site resolver** decides tenant. Do not conflate the
two problems.

### P8 — Per-tenant trust roots stay per-tenant until a deliberate shared-store design

Documents, CryptoGen drive keys, and OAuth signing material remain under the tenant's
storage root (`sites/<id>/documents/…` or Flysystem locations bound to that tenant). Shared
object storage is allowed only when **prefix isolation is enforced by the storage layer and
key material remains tenant-scoped**
([subsystems.md](subsystems.md#security-encryption-keys-and-api-authorization)).

### P9 — Single-DB multi-tenant is an outcome-preserving evolution, not a sneak rename

A future shared database is acceptable only if it preserves:

- no cross-tenant reads/writes without hub-level, audited authority;
- per-tenant encryption / OAuth trust roots (or a designed key hierarchy that is strictly
  stronger);
- upgrade and backup stories that cannot partially apply schema to one tenant and leave
  another corrupt;
- clear operational export / delete of one tenant (offboarding / right-to-erasure).

Until that design is written and accepted as its own ADR, **one database per tenant remains
the supported isolation mechanism**. **Do not start single-DB work before the shared
resolver and multi-site tests exist.**

### P10 — CLI and cron name the site explicitly

When more than one site is configured, background jobs and CLI commands **require** an
explicit site (e.g. `--site=<id>` and/or a deliberate per-process `OPENEMR_SITE`). No
silent default to `default`. Single-site installs may keep today's convenience behavior.

### P11 — Multi-site services obey `config/README.md` DI rules

New multi-site / tenant services wired into the container **must** follow
[`config/README.md`](../../config/README.md):

- constructor injection only;
- no `$GLOBALS`, `OEGlobalsBag`, service locators, or static singletons for dependencies;
- no construction side effects;
- no singleton API on the service class.

The container itself may still reuse instances **per request**. Do not add a second
process-wide site singleton.

---

## 5. Dependency injection architecture (current) and multi-site impact

This section is the analytical bridge between OpenEMR’s **emerging DI stack** and multi-site.
It is descriptive of **master today**, then prescriptive for implementation phases.
Authoritative DI *rules* for services live in [`config/README.md`](../../config/README.md);
do not weaken those rules for multi-site convenience.

### 5.1 What exists today (three concurrent worlds)

OpenEMR does **not** use PHP-DI. Dependency wiring is split across three patterns that can
disagree on **which site is active**:

| World | Entry / mechanism | How site is chosen | DB / files |
|---|---|---|---|
| **A. Firehed PSR-11 container** | `bootstrap.php` → `Firehed\Container\AutoDetect::instance('config')`; used by `public/index.php` and experimental CLI | Process env `OPENEMR_SITE` via `config/env.php` (**defaults to `default`**; file comments: CLI only, not real multi-site) | `config/database.php` → `DatabaseConnectionOptions::forSite("sites/$site")`; `config/services.php` → Flysystem `Manager` under `sites/$OPENEMR_SITE` |
| **B. Legacy web bootstrap** | `interface/globals.php` (and most `interface/` / portal scripts) | Request / session / host → `site_id` → `$GLOBALS['OE_SITE_DIR']` / `OEGlobalsBag` | Classic `sql.inc.php` / `QueryUtils` path using site `sqlconf.php` |
| **C. Transitional static locator** | `OpenEMR\BC\ServiceContainer` | Reads `OEGlobalsBag` `OE_SITE_DIR` (must already be set) | Cache, crypto, storage manager, install state, etc. |

Additionally:

- **`symfony/dependency-injection`** is on the Composer graph as part of the Symfony component
  stack; it is **not** the application container for OpenEMR entrypoints.
- **`src/Core/Kernel.php` / `OEHttpKernel`** support the legacy-ish kernel/event path; they are
  not a substitute for request-scoped tenant binding in Firehed.
- **API** resolves site in `SiteSetupListener` (path segment + `sites/<id>` validation) — a
  fourth partial resolver that should converge on the shared one (Phase 1).

`config/README.md` states plainly: **the DI container is not yet fully integrated**. Only
entrypoints should `get()` from the container; the container must not be passed into domain
services. That remains true for multi-site work.

### 5.2 Container configuration map (site-sensitive definitions)

| Config file | Responsibility | Multi-site sensitivity |
|---|---|---|
| `config/env.php` | `LOG_LEVEL`, **`OPENEMR_SITE`** | **Critical.** Env default `default` freezes tenant for the whole process |
| `config/app.php` | `installRoot`, `webRoot` | `installRoot` is fine process-wide; `webRoot` still incomplete for subdirectory installs (#12690) |
| `config/database.php` | DBAL `Connection`, `ConnectionManager`, `DatabaseConnectionOptions`, Doctrine | **Critical.** Options and connections are built from `OPENEMR_SITE` once and reused by the container |
| `config/services.php` | `FallbackRouter`, `ManagerInterface` (documents FS), logger, HTTP client, installer | **Critical for files.** `Manager` paths use `installRoot` + `OPENEMR_SITE` |
| `config/psr.php` | PSR-3/17/18/20 bindings | Usually site-agnostic |
| `config/sessions.php`, `audit.php`, … | Cross-cutting | May become site-sensitive when sessions/audit are tenant-prefixed |

Firehed’s default behavior **reuses** resolved services for the life of the container
instance. On a long-lived worker that handled multiple tenants without rebuilding the
container, a connection or filesystem bound to site A would be wrong for site B. Web PHP-FPM
is usually one request per container instance **if** `bootstrap.php` runs each request — but
the **env site** can still be wrong for that request.

### 5.2.1 Legacy connection path: `DatabaseConnectionFactory`

Most of the running application still opens MySQL through **legacy helpers**, not through
the Firehed `Connection` service alone. The seam is:

```
sites/<id>/sqlconf.php
    → DatabaseConnectionOptions::forSite(OE_SITE_DIR or sites/$OPENEMR_SITE)
        → DatabaseConnectionFactory::createAdodb()   # library/sql.inc.php era
        → DatabaseConnectionFactory::createMysqli()  # Gacl, audit, installer-ish paths
        → DatabaseConnectionFactory::createDbal()    # Database::instance(), some BC
```

| Fact | Implication for multi-site |
|---|---|
| Factory is **`@deprecated`** for *new* code | Prefer QueryUtils / DI DBAL; do not add new factory call sites |
| Factory does **not** choose the site | Tenant must already be correct in options; factory only materializes connections |
| **`createDbal()`** uses `toDbalParams()` | Host/port **or** `unix_socket` already work when options say so |
| **`createAdodb()`** rejects null host | Throws: ADODB path **does not yet support unix sockets** — requires host/port |
| **`createMysqli()`** | Explicit **TODO**: socket support not finished; still host/port-oriented |
| Pooling helpers | `detectConnectionPersistenceFromGlobalState()` still reads `OEGlobalsBag` / session — BC only; do not extend |
| Call sites today | `library/sql.inc.php`, `Database::instance()`, `EventAuditLogger`, `Gacl`, `Installer`, tests |

**Preservation impact:**

1. **Credentials / options work (Phase 3)** must feed **options** that every factory method can
   consume. Password-out-of-file helps all three drivers equally.
2. **“Socket first-class”** is **not done** until ADODB and mysqli factory methods honor
   `DatabaseConnectionOptions::$unixSocket` (or those drivers are retired from the hot path).
   Document deploy constraint until then: socket-only MariaDB is safe for **DBAL/DI** paths;
   **full app** multi-site still needs host/port **or** completed factory socket work.
3. **Phase 1 resolver** must run before first `Database::instance()` / `sql.inc.php` connect so
   the singleton and ADODB link match the request tenant.
4. New multi-site services must **not** call the factory; they take a DBAL `Connection` or
   repository via constructor DI ([`config/README.md`](../../config/README.md), P11).

### 5.3 Front controller interaction (why FC is not the villain)

```
public/index.php
  $container = require bootstrap.php;     # Firehed up; OPENEMR_SITE already fixed from env
  $request   = ServerRequest::fromGlobals();
  $file      = FallbackRouter->performLegacyRouting($request);
  unset($container, …);                   # container discarded before legacy run
  require $file;                          # legacy globals.php picks site from request/session
```

Implications:

1. **Routing works** without knowing the site: `FallbackRouter` only maps URL → file.
2. **Anything resolved from the container before `unset`** (logger is fine; a future
   controller that `get(SomeService::class)` which opens DB) uses **env site**, not
   request site.
3. **Legacy after `require`** uses **globals site**. Dual-stack pages that mix container-built
   services with legacy SQL are the foot-gun.
4. `bootstrap.php` correctly **forbids** DB, session, and HTTP-derived data — so **tenant
   resolution cannot live inside bootstrap**. It must run **after** the request (or CLI argv)
   is known, then **rebind or rebuild** site-scoped definitions.

### 5.3.1 Transition: front controller as the unified multi-tenant web entry

This subsection is the **activation and strangler plan** for making `public/index.php` the
single web composition root for **all tenants (sites)** on an install. It complements
[front-controller.md](front-controller.md); multi-site rules here win when they conflict with
“FC first, tenancy later.”

#### Goal

One HTTP doorway for every clinic on the tree:

```text
browser  →  web server  →  public/index.php  →  tenant bind  →  route or legacy require
```

URLs stay familiar (`/interface/...`, `/portal/...`, `/apis/...`, `?site=` or host-based
site ids). Operators do not get a different product URL scheme per tenant; they get a
**unified entry** that cannot silently attach the wrong site’s DB or documents.

#### Today (pre-activation)

| Path | Behavior |
|---|---|
| Direct `.php` under install root | Common; each script may bootstrap `globals.php` and pick site alone |
| `public/index.php` | Exists; **opt-in** via `.htaccess.example` / server config |
| Site selection | Split: request/session/host in legacy vs `OPENEMR_SITE` in Firehed |
| Multi-tenant safety | Depends on every entrypoint doing the right thing |

#### Target (FC activated + multi-tenant-safe)

```text
public/index.php
    │
    ├─ require bootstrap.php          # Firehed container; no DB/session/site
    ├─ ServerRequest::fromGlobals()
    ├─ TenantResolver::resolve($request)   # fail closed if multi-site + invalid/missing
    ├─ bind TenantContext into container   # options, DBAL, Flysystem, …
    ├─ align OE_SITE_DIR / session site    # legacy FallbackRouter path stays consistent
    │
    ├─ modern Router (growing)
    │     └─ $container->get(SomeController::class)->handle($request)
    │
    └─ FallbackRouter (shrinking)
          └─ prepareRuntime + require legacy script
                (same tenant; no second silent default)
```

CLI/workers are **not** this file; they share **bootstrap + TenantResolver** with explicit
`--site` / env (P10). Same resolver contract, different SAPI adapter.

#### Transition stages (strangler)

| Stage | Web server | Application behavior | Multi-tenant bar |
|---|---|---|---|
| **T0 — Docs / design** | Unchanged | This proposal | Direction only |
| **T1 — Opt-in FC** | Deploy rewrite to `public/index.php` (from `.htaccess.example` or vhost) on pilot hosts | Current FC + FallbackRouter | Measure only; still env-site risk |
| **T2 — Resolver on FC path** | Same | Resolve + bind tenant **before** any site-scoped `get()` or legacy `require` | **Required** for multi-site pilots: no split brain on FC traffic |
| **T3 — Default FC** | New installs / Docker images default document root or rewrites to `public/` | FC on by default; direct PHP access discouraged | Resolver mandatory whenever >1 site configured |
| **T4 — Shrink fallback** | Unchanged | Modern routes for hub, then high-traffic UI; FallbackRouter only for remainder | New multi-tenant surfaces are FC routes only (P7) |
| **T5 — Detect bypass** | Optional deny rules on legacy doorways | `FRONT_CONTROLLER_USED` (or successor) + logging/alerts if bypassed | Bypass on multi-site = misconfiguration |

T2 aligns with **Phase 1** of this document; T1 can start earlier for single-site. **Do not
make FC default on multi-site hosts without T2.**

#### Request identity (what the unified entry must accept)

The resolver (one implementation, many adapters) should accept, in a documented precedence
order (exact order is an open product choice; fail closed on conflict):

- Explicit query/body site id where historically used (`site=`),
- Host / vhost mapped site id (already partially used in root `index.php`),
- Session site id **only if** it matches the request-derived site (or is being established at
  login) — never “session says default, URL says clinicb → run as default,”
- Path-segment site id where API already uses it (`SiteSetupListener`).

Single-site installs may omit an explicit site when exactly one configured site exists.

#### What must not happen at the unified entry

- Resolving tenant inside `bootstrap.php` (no request there).
- Opening DB or documents before tenant bind.
- Serving FC traffic on multi-site with only process-wide `OPENEMR_SITE=default`.
- Re-picking a different site inside legacy after FallbackRouter (second chance defaults).
- New multi-tenant admin/setup as parallel root scripts outside FC (P7).

#### Relationship to Doctrine / `config/`

As more code uses Firehed + `config/database.php` (Doctrine DBAL/ORM), the unified entry is
the **only** place that should stamp the active site onto that graph for a web request.
Legacy `DatabaseConnectionFactory` consumers must see the **same** site via `OE_SITE_DIR`
aligned in T2 (see §5.2.1).

#### Exit criteria for “FC is the multi-tenant entry”

- [ ] Multi-site deploy docs describe FC activation (rewrite/`public` docroot).
- [ ] With two sites, FC request for site B never reads/writes site A’s DB or documents
      (automated test).
- [ ] Invalid site on multi-site FC request fails closed (4xx/controlled error), no silent
      `default`.
- [ ] Hub and future multi-tenant UI register on FC routes, not new root PHP doorways.
- [ ] Direct legacy entry on multi-site is documented as unsupported or blocked in hardened
      deploys.

### 5.4 Concrete multi-site failure modes caused by DI-as-is

1. **Split brain:** legacy UI on `?site=clinicb` while a container-fetched service writes to
   `sites/default` DB or documents.
2. **Silent default:** missing `OPENEMR_SITE` → `default` even on multi-site hosts.
3. **Global env DB credentials (#15423-class):** one process-wide password/dsn applied through
   container definitions to every tenant.
4. **Cached site-scoped services:** `DatabaseConnectionOptions`, `Connection`, `Manager`
   memoized for the wrong tenant if the container outlives a site switch (CLI daemons,
   future roadrunner/swoole, mistaken static hold of the container).
5. **`Database::instance()` singleton:** first connect freezes DBAL for whatever
   `OE_SITE_DIR` was at construction time — same class of bug if site was wrong or changes.
6. **Socket gap on legacy factory drivers:** options allow unix socket, but
   `DatabaseConnectionFactory::createAdodb` / `createMysqli` do not fully implement it —
   socket-only multi-site deploys break classic SQL until factory parity lands.
7. **ServiceContainer vs Firehed drift:** code using `ServiceContainer::getStorageManager()`
   follows `OE_SITE_DIR`; code using Firehed `ManagerInterface` follows `OPENEMR_SITE`.
8. **Non-root / subdirectory deploys** (`webRoot` FIXME): multi-site host-based resolution
   and asset URLs interact with incomplete DI app config (#12690).

### 5.5 Target DI shape for multi-site (normative for later phases)

Align with `config/README.md` **and** fail-closed tenancy:

1. **Bootstrap** remains site-agnostic (no DB, no request).
2. **Entrypoint** (FC, API kernel, CLI Application) obtains the raw request or argv.
3. **Shared `TenantResolver`** (or equivalent) validates tenant; **no** unsafe coalesce to
   `default` on multi-site.
4. **Site-scoped bindings** are applied in one place:
   - preferred: container definitions factory that takes `TenantContext` / site id so
     `DatabaseConnectionOptions`, `ConnectionManager`, and `ManagerInterface` are created
     for that tenant only; or
   - rebuild/branch a request-scoped container overlay after resolution.
5. **Entrypoint** `get(Controller::class)` and dispatch; controllers receive
   `TenantContext` + collaborators via **constructor injection** only.
6. **Legacy FallbackRouter path** must receive the **same** resolved site (set
   `OE_SITE_DIR` / session site) **before** `require`, so worlds A and B do not diverge.
7. **CLI:** multi-site requires explicit `--site` / env for that process only (P10); one
   process → one tenant unless a future supervised multi-tenant runner rebuilds scope per
   job.
8. **Do not** put the container into the container (`config/psr.php` already forbids PSR-11
   self-registration). Do not pass the container into domain services.
9. **Do not** “fix” multi-site by reading `OEGlobalsBag` inside a Firehed-defined service
   — that violates `config/README.md` and re-hides the dependency.

### 5.6 Impact on phased delivery

| Phase | DI impact |
|---|---|
| **1 Resolver** | Must integrate at FC/API/CLI **after** bootstrap and **before** first site-scoped `get()`. May require Firehed definition changes so `OPENEMR_SITE` is not a frozen env default for web. |
| **2 Tests** | Two-site tests must boot container (or legacy) **per site** and assert no cross-site connection reuse. |
| **3 Credentials** | Credential resolver → `DatabaseConnectionOptions`; wire DI DBAL without globals. **Also** extend or retire `DatabaseConnectionFactory` ADODB/mysqli socket gaps so legacy `sql.inc.php` matches options; no new factory call sites. |
| **4 Hub** | Hub controllers are container entrypoints on `default` tenant only; still no locators inside actions. |
| **5 TenantContext** | Becomes a normal constructor dependency for new services. |
| **6 Single-DB** | Would change what `DatabaseConnectionOptions` means (one connection, tenant discriminator) — still DI-clean, separate ADR. |

**Bottom line:** multi-site survival depends less on replacing Firehed and more on **binding
tenant identity into the Firehed graph the same way the request does**, while migrating
services toward constructor DI rules in `config/README.md`. Until that binding exists,
treating “DI is multi-site incompatible” is a misdiagnosis; **unbound process-wide site
config** is the defect.

### 5.7 TenantResolver implementation strategy (Phase 1)

This is the **implementation plan** for the shared site/tenant resolver. Names below are
illustrative; the contract matters more than the final class names. All new types must obey
[`config/README.md`](../../config/README.md) (constructor DI, no globals/locators).

#### 5.7.1 Problem the resolver owns

Today site id is chosen independently in several places (`globals.php`, `SiteSetupListener`,
`OPENEMR_SITE`, root `index.php`, CLI flags). The resolver’s job is to be the **only**
authoritative “what tenant is this execution?” answer for a given SAPI invocation, then hand
that answer to DI bind + legacy alignment.

It does **not** open the database, load globals, authenticate users, or render HTML.

#### 5.7.2 Suggested types (illustrative)

| Type | Responsibility |
|---|---|
| `TenantId` | Validated non-empty site id string (directory-safe charset); no “default” magic beyond explicit config |
| `TenantContext` | Immutable: id, site directory path, documents root, install-state flag (from `$config` marker / sqlconf presence) |
| `TenantRegistry` | Lists configured tenants (dirs under `sites/` with `sqlconf.php`, or future registry) |
| `TenantResolver` | From a **resolution request** (web or CLI), returns `TenantContext` or a typed failure |
| `TenantBinder` (or resolver method) | Applies context to Firehed site-scoped defs + sets legacy `OE_SITE_DIR` / session site for FallbackRouter |

Place under something like `src/Common/Tenant/` or `src/BC/Tenant/` during transition — exact
namespace is an implementation choice; prefer `OpenEMR\` PSR-4, not new globals.

#### 5.7.3 Resolution inputs (SAPI adapters)

Build a small **input DTO** so the core algorithm is SAPI-agnostic:

```text
TenantResolutionRequest
  - candidateFromQuery: ?string      # site=
  - candidateFromHost: ?string       # HTTP_HOST / vhost map
  - candidateFromPath: ?string       # API first segment (SiteSetupListener)
  - candidateFromSession: ?string    # existing session site_id
  - candidateFromCli: ?string        # --site= / argv
  - candidateFromEnv: ?string        # OPENEMR_SITE (workers only when explicit)
  - configuredTenantCount: int
  - installRoot: string
```

| Adapter | Fills |
|---|---|
| Web (FC `public/index.php`) | query, host, path (if any), session |
| API (converge `SiteSetupListener`) | path segment primarily; align with FC when API is behind FC |
| CLI / cron | `--site` / env; **required** when `configuredTenantCount > 1` (P10) |
| Tests | Explicit candidates only |

#### 5.7.4 Algorithm (normative behavior)

1. **Load registry** — configured tenants = site dirs that look real (e.g. contain
   `sqlconf.php`). Empty registry → install/setup path, not silent `default` invent.
2. **Single-tenant fast path** — if exactly one configured tenant, allow omitting explicit
   candidate (match root `index.php` spirit); context = that tenant.
3. **Multi-tenant** — require a non-empty explicit candidate from the allowed sources.
4. **Precedence** (product-tunable, but must be documented and tested). Recommended default:
   - CLI: CLI flag > env (only if intentionally set for this process) > fail
   - Web: path segment (API) > query `site` > host map > session **only if equal to
     request-derived or establishing login** > fail  
   Never: session alone overrides a conflicting URL/host on multi-site.
5. **Conflict** — if two high-precedence sources disagree (e.g. path `clinicb` vs query
   `clinica`), **fail closed** (do not pick winner quietly).
6. **Validate** — charset (no `..`, no slashes; align with existing site id rules);
   must be in registry (or allowed “needs setup” empty dir policy if product keeps that);
   optional: reject unknown hosts.
7. **Build `TenantContext`** — paths under `installRoot/sites/{id}`.
8. **Bind** — see §5.7.6.

#### 5.7.5 Fail-closed outcomes

| Condition | Web result | CLI result |
|---|---|---|
| Multi-site, no candidate | 400/404 or controlled error page; **no** default site DB | Non-zero exit; message names missing `--site` |
| Unknown site id | 404-equivalent; no disclosure beyond “invalid site” as needed | Non-zero exit |
| Conflicting candidates | 400; log both candidates at warning without secrets | Non-zero exit |
| Single-site, no candidate | OK → the only tenant | OK → the only tenant |

Logging: tenant id and source used; never passwords. Use PSR-3 context arrays.

#### 5.7.6 Binding strategy (after resolve)

Order matters:

1. Resolve `TenantContext` (pure).
2. **Bind into container** so the next `get(DatabaseConnectionOptions::class)`,
   `Connection`, `ManagerInterface`, etc. use this site — not frozen `OPENEMR_SITE` from
   env alone. Implementation options (pick one in the Phase 1 PR, document it):
   - **A.** Request-scoped container overlay / child container with overridden
     `OPENEMR_SITE` + factories; or
   - **B.** Replace env-derived site key with a `TenantContext` service defined as
     factory that reads a request-scoped holder set by the entrypoint; or
   - **C.** Rebuild site-scoped services explicitly in the binder (only if A/B blocked).
3. **Legacy align** — set `OE_SITE_DIR` (and session site when appropriate) **before**
   `FallbackRouter` `require`, so `DatabaseConnectionFactory` / `sql.inc.php` /
   `Database::instance()` see the same tenant.
4. Only then: modern route or legacy include.

Do **not** implement bind by reading `OEGlobalsBag` inside `config/database.php` service
classes — that violates constructor DI. The entrypoint/binder sets context; services receive
it.

#### 5.7.7 Convergence with existing code

| Existing | Strategy |
|---|---|
| `SiteSetupListener` | Delegate path-segment parse to shared resolver/registry validation; delete duplicate rules over time |
| `interface/globals.php` site block | Eventually call resolver or consume already-bound context when under FC; avoid second independent default |
| `config/env.php` `OPENEMR_SITE` | Keep for **CLI single-process** workers; web FC must not rely on it as sole source |
| Root `index.php` host/site pick | Move host mapping into registry/resolver host adapter |
| Session `site_id` | Confirm-only after resolve; login flows set session to resolved id |

#### 5.7.8 Testing matrix (Phase 1–2)

| Case | Expect |
|---|---|
| One site, no `site` query | That site’s context |
| Two sites, `?site=b` | Context b; DB options path `sites/b` |
| Two sites, missing site | Fail closed |
| Two sites, `site=a` vs session `b` | Fail or request wins per documented rule — **never silent session win** |
| Two sites, unknown id | Fail closed |
| CLI multi-site without `--site` | Fail |
| CLI `--site=b` | Context b |
| FC path + legacy require | `OE_SITE_DIR` matches resolver |
| FC path + container DBAL get | Same site as legacy |

Isolated unit tests for algorithm; integration/FC tests for bind (Phase 2).

#### 5.7.9 Non-goals for the first resolver PR

- Rewriting all of `globals.php`
- Single-DB multi-tenant row filters
- Replacing `DatabaseConnectionFactory`
- Building the full authenticated hub
- Changing site id character rules beyond centralizing existing validation

#### 5.7.10 Delivery slices

| Slice | Ship |
|---|---|
| **1a** | `TenantId`, registry, pure resolve algorithm + isolated tests |
| **1b** | Web adapter + FC entrypoint hook + legacy `OE_SITE_DIR` align |
| **1c** | Container bind for `DatabaseConnectionOptions` / FS manager |
| **1d** | CLI adapter + multi-site requires `--site` |
| **1e** | API `SiteSetupListener` convergence |

Slices 1a→1c are the minimum before calling Phase 1 “done” for FC multi-site pilots (T2 in
§5.3.1).

### 5.8 Migrating legacy global state to `TenantContext`

This section is the **strangler plan** for moving tenant-scoped state out of `$GLOBALS` /
`OEGlobalsBag` / session ad-hoc keys and into an explicit **`TenantContext`** (and related
constructor-injected services). Prefer the word **tenant** for the isolation unit in new
code and docs; retain **site** only where it is an existing on-disk path, query param, or
legacy identifier (`sites/`, `site_id`, `OE_SITE_DIR`, `OPENEMR_SITE`).

#### 5.8.1 Why this migration exists

Legacy OpenEMR boot (`interface/globals.php`) still materializes tenant identity as global
bag entries, for example:

| Legacy key / pattern | Role today |
|---|---|
| Session `site_id` | Selected tenant id string |
| `OE_SITES_BASE` | Parent directory of all tenant trees |
| `OE_SITE_DIR` | Absolute path `…/sites/{id}` |
| `OE_SITE_WEBROOT` | Web path to tenant assets |
| Tenant `config.php` require | Per-tenant PHP config side effects |
| Paths derived from `OE_SITE_DIR` | edi, documents, certificates, … |
| `incoming_site_id` (and similar) | Ad-hoc request copies into the bag |

`OEGlobalsBag` improves encapsulation versus raw `$GLOBALS`, but it remains a **process-wide
mutable bag**. That conflicts with:

- constructor DI ([`config/README.md`](../../config/README.md)),
- request-scoped multi-tenant FC entry (§5.3.1 / §5.7),
- testability (hard to run two tenants in one process without bag pollution).

`TenantContext` is the typed replacement for **tenant-scoped** values. It is not a second
globals bag.

#### 5.8.2 Target shape

```text
TenantResolver  →  TenantContext  →  constructors / TenantBinder
                         │
                         ├─ id: TenantId
                         ├─ filesystemRoot: path to sites/{id}   (legacy OE_SITE_DIR)
                         ├─ webPath: sites/{id} web prefix     (legacy OE_SITE_WEBROOT)
                         ├─ sitesBase: parent dir              (legacy OE_SITES_BASE)
                         └─ installState / flags

Tenant-scoped services (DB options, Flysystem Manager, crypto paths, …)
    receive TenantContext or narrower ports — never OEGlobalsBag for tenant identity.
```

Session may still **store** `site_id` as a string for cookie continuity, but **authorization
and DB open** must use the resolved `TenantContext` for this request, not “whatever is in
the bag.”

#### 5.8.3 Classification of legacy state

| Class | Examples | Migration |
|---|---|---|
| **A. Tenant identity** | `site_id`, `OE_SITE_DIR`, `OE_SITE_WEBROOT`, `OE_SITES_BASE` | → `TenantContext` / registry; bag becomes facade during transition |
| **B. Tenant-derived paths** | `edi_271_file_path`, documents paths under site dir | → methods on context or path service taking `TenantContext` |
| **C. Tenant config file side effects** | `require sites/{id}/config.php` | → explicit loader returning config object; no ambient require in new code |
| **D. Request copies** | `incoming_site_id` | → stay on `Request` / resolution DTO; do not re-park in globals |
| **E. Non-tenant globals** | `webroot`, kernel, many app settings | → stay on `OEGlobalsBag` or future app config **until** their own migration; out of scope here except “do not overload them with tenant id” |

This section owns **A–D**. Class E remains the broader globals-bag program (v8+).

#### 5.8.4 Strangler stages (G0–G5)

| Stage | What ships | Legacy bag behavior |
|---|---|---|
| **G0** | `TenantContext` + resolver (§5.7) exist | Bag still primary for most code |
| **G1** | **TenantBinder** writes context → bag (`OE_SITE_*`, session `site_id`) **and** container | Dual-write: old readers keep working; FC path authoritative |
| **G2** | Facades: helpers like “current tenant dir” read **context holder first**, bag second | New code forbidden from `OEGlobalsBag::get('OE_SITE_DIR')` |
| **G3** | High-churn modules migrate to constructor `TenantContext` | Bag still filled for unmigrated UI |
| **G4** | `globals.php` tenant block becomes thin: resolve/bind only when not already bound by FC | Direct entry scripts call same binder or fail if multi-tenant without FC |
| **G5** | Bag tenant keys **deprecated** (`Deprecation::emit` / static analysis); optional removal after window | Tenant identity only via context / DI |

**G1 is part of Phase 1 (slice 1b/1c).** G2–G3 span Phase 5. G4–G5 are later cleanup and may
track the wider globals-bag migration.

#### 5.8.5 Dual-write binder rules (G1)

After `TenantResolver` succeeds:

1. Set request-scoped **context holder** (DI) — source of truth for the rest of the request.
2. Mirror into legacy keys for unmigrated code:
   - session `site_id` = context id (when session is writable / appropriate),
   - `OE_SITES_BASE`, `OE_SITE_DIR`, `OE_SITE_WEBROOT` on `OEGlobalsBag` / `$GLOBALS` as
     required by current readers.
3. **Never** the reverse as authority: do not let a later bag mutation change the bound
   context mid-request without an explicit re-resolve (should be rare; prefer immutable
   context per request).
4. If bag and context disagree, treat as programming error: log and fail closed in
   development; log + prefer context in production until G5.

#### 5.8.6 Read-path migration pattern (G2–G3)

**Before (legacy):**

```php
$dir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
```

**After (target):**

```php
public function __construct(
    private readonly TenantContext $tenant,
) {}

// ...
$dir = $this->tenant->filesystemRoot();
```

**Transitional facade (G2 only):**

```php
// e.g. TenantPaths::dir(): string
// 1) if request-scoped TenantContext present → use it
// 2) else legacy bag (and Deprecation::emit in FC mode)
```

Facades must live in `src/`, be thin, and disappear as call sites migrate. Do not add new
facade call sites in greenfield controllers.

#### 5.8.7 Session and “no coalesce” rules

- Do not introduce `session site_id ?? 'default'` (or bag equivalents) in new code.
- Multi-tenant: missing/invalid tenant → fail closed (§5.7.5).
- Login/setup may **set** session tenant id after successful resolve; subsequent requests
  still re-validate against registry and request identity (§5.7.4).
- Portal and API sessions follow the same rule: session confirms, resolver decides.

#### 5.8.8 Interaction with `DatabaseConnectionFactory` and Doctrine

| Consumer | Today | After G1+ |
|---|---|---|
| `DatabaseConnectionOptions::forSite()` | Path string from bag or env | Path from `TenantContext` |
| `DatabaseConnectionFactory` | Options only | Unchanged opener; options must reflect bound tenant |
| `Database::instance()` | First call freezes bag-based options | Must run only after binder; long-term replace singleton |
| Firehed `config/database.php` | `OPENEMR_SITE` env | Context / binder override (§5.7.6) |

#### 5.8.9 Testing and enforcement

| Mechanism | Use |
|---|---|
| Isolated tests | Context pure; binder dual-write with fake bag |
| FC two-tenant tests | Bag mirrors context; DB paths differ per tenant |
| PHPStan (future) | Forbid `OE_SITE_DIR` / `site_id` bag reads in `src/` new code (candidate rule) |
| Code review | No new tenant identity via `$GLOBALS` / bag in features touching multi-tenant |

#### 5.8.10 Non-goals

- Renaming on-disk `sites/` directory or URL param `site` in the first migration waves
- Moving all non-tenant globals off `OEGlobalsBag` in this program
- Single-DB tenant row filters (Phase 6 ADR)
- Instant removal of bag keys without a deprecation window

#### 5.8.11 Mapping to delivery phases

| Globals stage | Multi-site phase |
|---|---|
| G0–G1 | Phase 1 (resolver + bind) |
| G2 | Early Phase 5 (facades + stop new bag reads) |
| G3 | Phase 5 (services take `TenantContext`) |
| G4–G5 | Post–Phase 5 / globals-bag epic |

### 5.9 Security and isolation requirements (multi-tenant)

This section states **normative security and isolation requirements** for preserving
multi-tenant (multi-site) OpenEMR. Prefer **tenant** for the isolation unit; **site** only
for legacy paths and identifiers (`sites/`, `site_id`, `OE_SITE_DIR`, `OPENEMR_SITE`).

These requirements apply whether the deploy is bare metal, VM, or containers. Containers can
**raise** the isolation ceiling; they do not remove the need for application-level tenant
hygiene when multiple tenants share one code tree and one PHP runtime.

#### 5.9.1 Isolation model and threat posture

| Model | What is shared | What must stay separate |
|---|---|---|
| **Supported multi-tenant (this program)** | Code tree, PHP workers (often), optional Redis host, optional object-storage *account* | DB schema (or future row scope), documents/keys, sessions, resolved tenant context, secrets |
| **Hard isolation** | Little or nothing | Separate OS/container/network per tenant — **recommended** when tenants are mutually hostile or untrusted code is installed per clinic |

**Assumption for the supported model:** tenants are distinct practices that trust the
**operator** of the shared install, not each other. A compromise of the shared PHP process
can still cross tenants; mitigations below reduce blast radius and eliminate *accidental*
cross-tenant access (the dominant historical failure mode).

#### 5.9.2 Security objectives

1. **No accidental cross-tenant data access** (wrong DB, documents, or keys due to resolution
   bugs, defaults, or DI/env split).
2. **No credential sprawl** on disk (passwords in `sqlconf.php`, world-readable secrets).
3. **Least privilege** between tenants at the database and storage layers.
4. **Authenticated, least-privilege control plane** for cross-tenant ops (hub on default
   tenant only).
5. **Fail closed** when tenant identity is missing, invalid, or conflicting.
6. **Auditability** of cross-tenant administrative actions and security-relevant failures.
7. **Per-tenant trust roots** for crypto and OAuth so one tenant’s key loss does not decrypt
   another’s data by design.
8. **Honest limits:** document when operators must choose hard isolation instead.

#### 5.9.3 Requirement catalog

Requirements use **MUST / SHOULD / MAY** in the RFC 2119 sense.

##### Identity and request binding

| ID | Requirement |
|---|---|
| **I-1** | Every web/API/CLI execution that touches tenant data **MUST** run under exactly one resolved `TenantContext` (or equivalent) before DB or document I/O. |
| **I-2** | On multi-tenant installs, missing/unknown/conflicting tenant identity **MUST** fail closed (no silent default tenant). |
| **I-3** | Session tenant id **MUST NOT** alone override a conflicting request-derived tenant id (§5.7). |
| **I-4** | Firehed/DI and legacy (`OE_SITE_DIR` / factory) **MUST** agree on the active tenant for a given request after bind (§5.7.6, §5.8 G1). |
| **I-5** | CLI/cron on multi-tenant installs **MUST** require explicit tenant selection (`--site` or equivalent) (P10). |

##### Data plane (database)

| ID | Requirement |
|---|---|
| **D-1** | Until a Phase 6 ADR, each tenant **MUST** use a distinct database (schema) as the supported isolation mechanism. |
| **D-2** | Each tenant **SHOULD** use a distinct DB user granted only on that tenant’s database. |
| **D-3** | DB passwords **MUST NOT** be stored in clear text in tenant PHP config files going forward (Phase 3); legacy clear-text **MUST** be deprecated on a published window. |
| **D-4** | Process-global env DB settings **MUST NOT** silently point every tenant at one database (#15423-class) on multi-tenant installs. |
| **D-5** | Connection openers (`DatabaseConnectionFactory`, DI DBAL) **MUST** consume options for the **bound** tenant only; no ambient “last site wins” without re-resolve. |
| **D-6** | Socket and TCP transports **MUST** be supported in options; legacy ADODB/mysqli socket gaps **MUST** be closed or explicitly constrained before claiming socket-only multi-tenant production (§5.2.1). |

##### Data plane (files, objects, keys)

| ID | Requirement |
|---|---|
| **F-1** | Patient documents and tenant private files **MUST** be stored under a tenant-scoped root (directory or object prefix). |
| **F-2** | CryptoGen drive keys and OAuth signing material **MUST** remain per-tenant unless a stronger shared key hierarchy is designed and accepted (P8). |
| **F-3** | Shared object storage (S3/Azure/GCS) **MAY** be used only with **enforced tenant prefix or bucket isolation** and no cross-tenant list/get by default credentials. |
| **F-4** | Backups of tenant trees **MUST NOT** be treated as safe to share across orgs once they contain keys; after Phase 3 they **MUST NOT** be equivalent to a password dump. |
| **F-5** | Key/document directory permissions **SHOULD** be verified after deploy/upgrade (operator checklist; e.g. restrictive modes on key material). |

##### Session and cache

| ID | Requirement |
|---|---|
| **S-1** | Session data **MUST** be partitioned by tenant (cookie binding and/or key prefix) so a session issued for tenant A cannot be accepted as tenant B by swapping query params alone. |
| **S-2** | Shared Redis/session backends **MUST** use tenant key prefix or separate logical DB index per tenant policy. |
| **S-3** | Caches that hold tenant data **MUST** include tenant id in the cache key space. |

##### Control plane (hub / provisioning)

| ID | Requirement |
|---|---|
| **C-1** | Cross-tenant administration **MUST** authenticate against the **default** tenant’s users/ACL (P3). |
| **C-2** | Enabled hub surfaces **MUST NOT** remain unauthenticated (`admin.php` status quo when enabled is non-compliant). |
| **C-3** | State-changing hub actions **MUST** use CSRF protection and **SHOULD** re-validate admin privilege each request. |
| **C-4** | Tenant create/clone **MUST** be ops-gated (env/policy), default deny (P4). |
| **C-5** | Hub actions that create tenants or scan cross-tenant status **SHOULD** emit audit events after successful commit. |

##### Application entry and code trust

| ID | Requirement |
|---|---|
| **E-1** | New multi-tenant web features **MUST** enter via `public/index.php` routes once FC is the deploy standard (P7, §5.3.1). |
| **E-2** | Hardened multi-tenant deploys **SHOULD** detect or block non-FC PHP doorways (T5). |
| **E-3** | Custom modules that run in-process **MUST** be treated as part of the shared trust boundary; untrusted per-tenant code **MUST** use hard isolation instead. |
| **E-4** | New services **MUST** use constructor DI for tenant dependencies; no tenant identity via `$GLOBALS` / bag in new `src/` code (P11, §5.8). |

##### Compliance-adjacent

| ID | Requirement |
|---|---|
| **P-1** | Each tenant’s FHIR/SMART/OAuth trust root **MUST** remain independently manageable (keys, base URLs as deployed). |
| **P-2** | Cross-tenant bulk export or analytics **MUST NOT** ship without an explicit, audited product design (out of scope for Phase 0–5 defaults). |
| **P-3** | Logging **MUST NOT** include secrets or unnecessary PHI; use PSR-3 context; prefer tenant id over patient identifiers in infra logs. |

#### 5.9.4 Non-requirements (honest limits)

The supported multi-tenant model **does not** by itself provide:

- Confidential computing / hostile multi-tenant SaaS isolation inside one PHP worker,
- Guaranteed protection if an attacker can execute arbitrary PHP in the shared tree,
- Network segmentation between tenants without operator infrastructure,
- Automatic compliance certification per tenant (ops and clinical configuration still apply).

When those are required, operators **MUST** use separate instances/containers (hard
isolation) **in addition to** application requirements above.

#### 5.9.5 Controls mapped to delivery phases

| Phase | Primary controls delivered |
|---|---|
| **1 Resolver + bind** | I-1–I-5, E-4 (entry), S-1 foundation |
| **2 Two-tenant tests** | Regression proof for I-1–I-4, D-5 |
| **3 Credentials + factory** | D-2–D-6, F-4 |
| **4 Authenticated hub** | C-1–C-5 |
| **5 TenantContext strangler** | E-4, I-4 durable, reduce bag attack surface |
| **FC T1–T5** | E-1–E-2 |
| **6 Single-DB ADR (future)** | Re-specify D-1 and row-level rules; cannot weaken I-* or F-2 |

#### 5.9.6 Verification checklist (implementation / ops)

**Automated (CI / tests)**

- [ ] Two-tenant FC test: request tenant B never reads tenant A DB or documents
- [ ] Multi-tenant missing/invalid tenant → fail closed
- [ ] CLI multi-tenant without explicit tenant → non-zero exit
- [ ] No clear-text password written by installer for new tenants
- [ ] Hub unauthenticated access denied when hub is enabled

**Operational**

- [ ] Distinct DB users per tenant where platform allows
- [ ] Secrets via env/secret manager; backup encryption and access control
- [ ] Key file modes verified post-deploy
- [ ] Session/cache backend tenant partitioning configured
- [ ] Document hard-isolation recommendation for hostile tenants

#### 5.9.7 Relationship to earlier sections

| Topic | Section |
|---|---|
| Shared process honesty | §2.4 |
| Principles P2–P8, P10–P11 | §4 |
| Factory / sockets | §5.2.1 |
| FC entry | §5.3.1 |
| Resolver fail closed | §5.7 |
| Globals strangler | §5.8 |
| Brief compliance notes | §8 |

---

## 6. Target architecture

### 6.1 Request path (web)

```
HTTP request
    │
    ▼
public/index.php          # FRONT_CONTROLLER_USED (routing only)
    │
    ├─ bootstrap.php      # DI only — no DB, no session, no globals
    │
    ├─ TenantResolver     # ONE implementation: host / path / query; validate registry
    │      │
    │      └─ binds TenantId + paths into container (request-scoped)
    │         (same contract used by API, portal, CLI)
    │
    ├─ modern Router      # hub admin, APIs, migrated UI
    │      │
    │      └─ controllers receive TenantContext + Request via DI
    │
    └─ FallbackRouter     # legacy files; prepareRuntime + require
             │
             └─ legacy sees OE_SITE_DIR / site_id already set from resolver
                (must not re-pick a different site via silent default)
```

**Site / tenant resolution runs once at the edge**, before DB open and before legacy include.
`config/database.php` already does `DatabaseConnectionOptions::forSite("sites/$site")` from
`OPENEMR_SITE`; web must set the same binding from the resolver (not only process env).

**Prior art to unify, not fork:** API already resolves site in `SiteSetupListener` (path
segment + directory validation). UI / legacy mostly resolve via `globals.php` + session /
query. CLI uses env / flags. The target is **one resolver** with thin adapters per SAPI —
aligned with "unify the logic for multi-site detection" in
[#15359](https://github.com/openemr/openemr/issues/15359).

### 6.2 Tenant context (conceptual API)

Introduce an explicit, injectable context (names illustrative):

- `TenantId` — validated non-empty string identifier (directory-safe).
- `TenantContext` — id, site directory path, documents root, install state.
- `TenantRegistry` — lists configured tenants; used by hub admin and resolvers.
- No service reaches into `$_GET['site']` or raw session keys for **authorization
  boundaries**; session may *confirm* the tenant after login but must match the resolved one.

This is the seam that later allows "TenantId → connection name / row scope" without rewriting
callers. **Centralizing this is valuable even if multi-site were later deprecated** (same
point as in #11387 / community discussion).

### 6.3 Database configuration without passwords on disk

Split today's `sqlconf.php` responsibilities:

| Concern | Stays on disk (site config) | Comes from secrets / env |
|---|---|---|
| Database name | yes | optional **per-site** override |
| DB user name | yes (prefer unique user per site) | optional **per-site** override |
| Host + port **or** unix socket path | yes (non-secret paths) | — |
| SSL CA / client cert **paths** | yes (files still on disk) | — |
| DB password | **no** | required when server auth needs it (**per-site**) |
| `$config` install marker | yes (or successor flag / registry) | — |

**Resolution order (proposal):**

1. Load site connection *descriptor* (evolved `sqlconf.php` or adjacent non-secret file —
   exact format is an open maintainer question; keep BC loaders during transition).
2. Resolve password via a credentials resolver (illustrative name
   `DatabaseCredentialsResolver`):
   - per-site env or mapped secret name (required pattern for multi-site),
   - `OPENEMR_DB_PASSWORD` only when **exactly one** site is configured (or explicitly
     single-tenant mode),
   - platform-injected env (ECS task secrets, Kubernetes secret env, Docker secrets),
   - optional external secrets-manager adapter selected by config.
3. Build `DatabaseConnectionOptions` with socket **or** TCP params + resolved password
   (empty password only when the server authenticator truly allows it — e.g. deliberate
   `unix_socket` plugin setups; not a silent default).

**Installer change:** `Installer::write_configuration_file()` must stop writing `$pass` in
clear text. It writes descriptor fields and documents how runtime obtains the secret.
Two-phase `$config` commit semantics remain (uncommitted `0`, then committed `1`).

**RDS / remote TCP:** first-class. Socket is an optimization for co-located DB, not a
requirement. SSL options already inferred from `documents/certificates/mysql-*` stay valid
for managed MySQL.

**Legacy openers:** `DatabaseConnectionFactory` turns options into ADODB, mysqli, or DBAL
connections for most of the app today (`sql.inc.php`, Gacl, audit, `Database::instance()`,
etc.). It does **not** select the tenant. DBAL already honors unix sockets via
`toDbalParams()`; ADODB/mysqli still need Phase 3 parity (see §5.2.1). New code must not add
factory call sites.

**Guard for global env DB settings:** any feature that injects database settings from the
environment ([#15423](https://github.com/openemr/openemr/issues/15423) and successors) must
**fail closed on multi-site** unless settings are clearly keyed per site. Shipping
process-global DB env that rewires every tenant to one database is a release blocker for
multi-site compatibility.

### 6.4 Hub administration (core-shaped)

Core needs a **minimal, authenticated hub** for multi-tenant ops:

- Login against **default** tenant users with a defined ACL (Administrators / equivalent).
- List tenant ids + coarse health (configured?, needs setup?, version drift) without a
  permanent unauthenticated surface.
- Entry to **ops-gated** setup for a new `site_id` (POST + CSRF + env / ops flag).
- Implemented as **controllers + Twig under `src/` + `templates/`**, routes on the front
  controller when that path is active.
- Root `admin.php`: remain default-off; add **real authentication** as soon as practical;
  once hub routes exist, prefer **redirect** to the authenticated hub (or keep 403) rather
  than growing the unauthenticated page.

Product-only extensions (statement release calendars, visitor counters, custom chrome) stay
out of core or arrive later as modules via events.

### 6.5 Sessions, cookies, and workers

- Session binding must include tenant identity so a session issued for tenant A cannot be
  accepted as tenant B by swapping query parameters alone.
- Shared Redis / session backends are allowed if **key prefix = tenant** (or separate
  logical stores); never one undifferentiated session pool across tenants.
- Hub admin session is default-tenant only, with privilege revalidation.
- **CLI / cron:** require `--site` (or equivalent) when multiple sites exist (P10).

### 6.6 Alignment with existing BC pieces

| Existing | Role under this proposal |
|---|---|
| `DatabaseConnectionOptions` | Keep; feed passwords from resolver; socket XOR TCP |
| `DatabaseConnectionFactory` | Legacy ADODB/mysqli/DBAL opener from options; finish socket parity; no new call sites |
| `Database::instance()` | BC singleton; must see correct `OE_SITE_DIR` before first connect |
| `ServiceContainer::getSiteInstallState()` | Read install marker from descriptor; still per site dir |
| `SiteSetupListener` | Prior art for API site resolution; converge on shared resolver |
| `FallbackRouter` | Routes to legacy files; must not be blamed for site selection |
| `bootstrap.php` | Stays DB-free; tenant bound after bootstrap per SAPI |
| `OPENEMR_SITE` | Valid for **single-tenant process** / explicit worker; not a silent substitute for request resolution on multi-tenant web |

---

## 7. Phased delivery (strangler)

Phases are independently shippable. **Order reflects community consensus:** shared resolver
and multi-site tests **before** large hub UI or single-DB work; credentials and authenticated
admin are parallel security tracks.

### Phase 0 — Document and freeze anti-patterns (this document)

- Land under `docs/architecture/`; link from the architecture hub.
- No runtime change required.
- **Docs PRs may refine this text without implementing runtime phases.**

### Phase 1 — One site resolver + fail closed (highest leverage)

- Implement per **§5.7 TenantResolver implementation strategy** (slices 1a–1c minimum; 1d–1e
  as follow-ups in the same phase track).
- Single API used by web (FC), API (`SiteSetupListener` convergence), portal, CLI, and
  container entrypoints.
- Eliminate unsafe silent fallback to `default` on multi-site.
- Bind resolved tenant into the DI container; align `OE_SITE_DIR` before legacy require.
- Align with [#15359](https://github.com/openemr/openemr/issues/15359) /
  [#11387](https://github.com/openemr/openemr/issues/11387) so the project does not end up
  with two official ways to pick a site.
- **Worth doing even if multi-site were later deprecated.**

### Phase 2 — Automated tests with two sites (including front controller)

- CI coverage: at least two configured sites; wrong-site refused; CLI `--site` behavior;
  paths through `public/index.php` / `FallbackRouter` where FC is exercised
  (`.github/workflows/test-frontcontroller.yml` and/or dedicated multi-site jobs).
- Regression guardrails against bugs in the class of
  [#14359](https://github.com/openemr/openemr/pull/14359).

### Phase 3 — Credentials out of the file + per-site DB users (security)

- Implement credentials resolver; wire `DatabaseConnectionOptions` for web + CLI.
- Change `Installer::write_configuration_file()` to omit clear-text password.
- Support TCP and unix socket descriptors equally **in options** and in **every** live opener:
  - DI / `createDbal()` / `toDbalParams()` (already socket-capable).
  - **`DatabaseConnectionFactory::createAdodb` and `createMysqli`** — complete unix-socket
    support (or document and enforce “host/port required until done”; do not claim
    socket-only production multi-site until legacy openers match options).
- Do not add new call sites to `DatabaseConnectionFactory` (class is `@deprecated`); prefer
  QueryUtils / injected DBAL.
- Document and, where installer-assisted, encourage **DB user per site**.
- Guard process-global env DB settings on multi-site
  ([#15423](https://github.com/openemr/openemr/issues/15423)).
- BC: if legacy `sqlconf.php` still contains `pass`, accept with deprecation for a published
  window, then refuse for **new** installs.
- Tests: credentials resolver precedence; installer write tests assert secrets absent;
  factory tests for host/port **and** unix socket on each remaining driver path.

### Phase 4 — Authenticated hub (replace unauthenticated `admin.php` surface)

- Real login against **default** tenant ACL.
- Ops env (or equivalent) gates for setup / clone; migrate off source-edited
  `$allow_multisite_setup` / `$allow_cloning_setup` when ready.
- Prefer routes on the front controller; strangler-shim `admin.php` to redirect or stay
  disabled-by-default with auth if temporarily kept.
- Thin legacy `setup.php` toward controller + installer service (may span releases).

### Phase 5 — `TenantContext` adoption in services (legacy globals strangler)

- Execute **§5.8** stages **G2–G3** (and plan G4–G5): migrate readers off `OE_SITE_*` bag
  keys to constructor-injected `TenantContext`.
- New services take `TenantContext` or a tenant-bound connection factory — not ad-hoc path
  strings and not `OEGlobalsBag` for tenant identity.
- Flysystem locations always from tenant-bound `ManagerInterface`.
- Transitional facades allowed only with deprecation; no new facade call sites in greenfield
  code.

### Phase 6 — (Optional, separate ADR) Single-DB multi-tenant

- **Only after Phases 1–2 at minimum** (resolver + tests), and preferably after credentials
  hardening: design row-level or schema-per-tenant-in-one-server mapping that preserves §4
  principles.
- Explicit backup, upgrade, export, and key hierarchy design required before any
  implementation PR.

### Suggested ownership split (non-binding)

Volunteers coordinate so there is **one** site-detection design:

| Track | Examples of work |
|---|---|
| Shared resolver + FC / module compatibility + two-site tests | Phases 1–2; align with Docker/FC maintainers |
| Credentials out of `sqlconf.php`, env guards, installer | Phase 3 |
| Authenticated hub / `admin.php` | Phase 4 |

A feature without owners will still fail; deprecation-by-neglect is the default without this
split.

---

## 8. Security and compliance notes

Normative multi-tenant isolation requirements live in **§5.9**. This section remains a short
index for reviewers.

- **Credential hygiene:** backups of tenant trees must no longer be equivalent to a password
  dump (F-4, Phase 3).
- **Key material:** losing `sites/<id>/documents/` still loses drive keys; operators must
  persist that tree ([subsystems.md](subsystems.md)) (F-2).
- **Privileged DB** (`secure_sqlconf.php` / priv-db HOWTO) should follow the same "no
  password on disk" rule when next touched (D-3).
- **Shared PHP risk:** container-per-site is stronger isolation; application mitigations are
  mandatory for accidental cross-tenant access (§5.9.1, §5.9.4).
- **Audit:** hub cross-tenant actions after successful commit (C-5; `AGENTS.md` audit guidance).
- **Certification:** per-tenant FHIR/SMART/OAuth trust roots (P-1;
  [compliance.md](compliance.md)).

---

## 9. Decision gate (authors and reviewers)

When a change touches multi-site or tenancy:

- **New code reading site id?** → shared resolver / validated tenant id — no unsafe
  coalesce to `'default'`.
- **DI / container DB connection?** → bound to request- or CLI-resolved tenant, not a stale
  process-wide default on multi-site web.
- **New container service?** → constructor DI only per [`config/README.md`](../../config/README.md)
  (no globals/locators/singletons); see §5 and P11.
- **New DB connection open?** → do not add `DatabaseConnectionFactory` call sites; inject
  DBAL/QueryUtils. Factory socket parity is Phase 3 BC work only (see §5.2.1).
- **Writing DB settings?** → no password field on disk; credentials resolver; per-site env
  on multi-site.
- **Global env DB config?** → must not silently apply one database to all sites (#15423-class
  guard).
- **CLI / cron on multi-site?** → explicit `--site` (or equivalent).
- **Connection transport?** → socket XOR host+port; both supported.
- **Cross-site UI or API?** → hub (`default`) + authz + CSRF; ops-gated provisioning.
- **New web entry?** → prefer `public/index.php` routes, not a new root script.
- **Documents / keys?** → tenant-scoped storage; no shared key directory across tenants.
- **Assuming one global DB connection for all clinics?** → forbidden unless a Phase 6 ADR
  exists and this change implements it deliberately.
- **Deprecating multi-site?** → prefer telemetry (#11370) and a completed or explicitly failed
  shared-resolver effort first.

---

## 10. Open questions for maintainers

Left for project decision (not silently assumed in implementation PRs):

1. **Exact on-disk format** after passwords leave `sqlconf.php` (minimal change to the
   existing array shape vs new descriptor file vs env-only non-secrets).
2. **Deprecation window length** for clear-text `pass` still present in existing installs.
3. **Whether authenticated hub (Phase 4) is mandatory** in the same releases as credentials
   (Phase 3), given Phases 1–2 are first.
4. **Host-based tenant resolution** (already partially used in root `index.php`) as a
   supported first-class strategy vs query-parameter-only for UI.
5. **Env flag names** replacing `$allow_multisite_setup` / `$allow_cloning_setup` and how
   they interact with Docker / flex entrypoints.
6. **Shape of per-site secret env** (`OPENEMR_DB_PASSWORD_<SITE>` vs secret-id map vs files).
7. **Telemetry (#11370):** what multi-site fields to collect before any deprecation decision.
8. **`DatabaseConnectionFactory` sockets:** complete ADODB/mysqli unix-socket support in
   Phase 3, or accept host/port-only for full-app multi-site until drivers are retired?

*(CLI `--site` when multiple sites exist is no longer an open product question — it is P10.)*

---

## 11. References (code, docs, and tracking)

| Topic | Location |
|---|---|
| Front controller | `public/index.php`, `bootstrap.php`, `src/BC/FallbackRouter.php`, [front-controller.md](front-controller.md) |
| DB options / socket | `src/BC/DatabaseConnectionOptions.php` |
| Legacy connection factory | `src/BC/DatabaseConnectionFactory.php` (ADODB/mysqli/DBAL; socket TODOs) |
| Legacy DB singleton | `src/BC/Database.php` |
| Installer write | `library/classes/Installer.class.php` → `write_configuration_file()` |
| Site install state | `src/BC/ServiceContainer::getSiteInstallState()` |
| DI rules / Firehed config | [`config/README.md`](../../config/README.md), `config/*.php`, `bootstrap.php` |
| DI DB wiring | `config/database.php`, `config/env.php` (`OPENEMR_SITE` FIXME) |
| DI analysis (multi-site) | §5 of this document |
| API site resolution | `src/RestControllers/Subscriber/SiteSetupListener.php` |
| Example opt-in rewrite | `.htaccess.example` |
| Root site picker | `index.php` |
| Legacy hub | `admin.php` (`OPENEMR_ADMIN_PHP_ENABLED`) |
| Legacy setup gates | `setup.php` (`$allow_multisite_setup`, `$allow_cloning_setup`) |
| Crypto / OAuth per site | [subsystems.md](subsystems.md#security-encryption-keys-and-api-authorization) |
| Migration blocker note | [migration.md](migration.md) |
| Privileged DB (legacy) | `Documentation/privileged_db/` |
| Enforcement roadmap | [enforcement.md](enforcement.md) |
| Multi-site / deprecation discussion | [GitHub #11387](https://github.com/openemr/openemr/issues/11387), [community thread](https://community.open-emr.org/t/saving-multi-site-from-deprecation/27299) |
| Unify multi-site detection (Docker plan) | [#15359](https://github.com/openemr/openemr/issues/15359) |
| Background services wrong-site fix | [#14359](https://github.com/openemr/openemr/pull/14359) |
| Env DB settings / multi-site guard | [#15423](https://github.com/openemr/openemr/issues/15423) |
| Telemetry before deprecation | [#11370](https://github.com/openemr/openemr/issues/11370) |
| Formal decision proposal | [multi-site-preservation-proposal.md](multi-site-preservation-proposal.md) |
| Architecture proposal PR | [#15980](https://github.com/openemr/openemr/pull/15980) |

---

## 12. Reviewer checklist (Phase 0 docs)

- [ ] Principles P1–P11 are acceptable as project direction (or list objections).
- [ ] Diagnosis accepted: **DI / `OPENEMR_SITE` split** is the primary FC-era bug; routing is
      not inherently incompatible with multi-site.
- [ ] Phase order accepted: **resolver + two-site tests first**; credentials + hub auth next;
      single-DB last / separate ADR.
- [ ] Phase 0 is docs-only.
- [ ] Current-state table matches master (hub gate, setup flags, `DatabaseConnectionOptions`).
- [ ] Hub architecture is "minimal authenticated core," not a mandate to import product UIs.
- [ ] Socket **and** TCP/RDS are both first-class in **options**; legacy
      `DatabaseConnectionFactory` ADODB/mysqli socket gap is acknowledged with a Phase 3 plan.
- [ ] Env DB settings are **per-site** on multi-site.
- [ ] CLI `--site` required when multiple sites exist (P10).
- [ ] Shared-process security limitation is acknowledged without abandoning hardening.
- [ ] Architecture hub routing table / decision gate / front-controller cross-link are
      consistent.
- [ ] Related issues (#11387, #15359, #14359, #15423, #11370) are correctly cited.
- [ ] §5 DI analysis matches current Firehed/`OPENEMR_SITE`/legacy split; P11 accepted.
- [ ] §5.3.1 FC unified multi-tenant entry (T1–T5) accepted; no default FC on multi-site without T2.
- [ ] §5.7 TenantResolver strategy accepted (fail closed, bind order, slices 1a–1c minimum).
- [ ] §5.8 globals → `TenantContext` strangler accepted (G1 dual-write; G2–G5 read migration).
- [ ] §5.9 security/isolation requirements accepted (I/D/F/S/C/E/P catalog + honest limits).
- [ ] §13 final summary and master roadmap accepted as the implementation sequencing guide.

---

## 13. Final summary and implementation roadmap

### 13.1 Final summary

**Decision this document supports:** preserve OpenEMR **multi-tenant isolation outcomes**
(implemented today as multi-site) while modernizing unsafe seams. Do **not** deprecate
multi-tenant installs solely because of the front controller or DI migration. Do **not**
freeze today’s clear-text passwords, unauthenticated hub, silent `default`, or process-wide
`OPENEMR_SITE` as acceptable end state.

**Diagnosis:** `FallbackRouter` can serve any tenant’s legacy scripts. The FC-era defect is
**unbound tenant identity** in the Firehed graph (env `OPENEMR_SITE`) disagreeing with
request/session resolution—and incomplete legacy openers for sockets
(`DatabaseConnectionFactory`).

**Strategy in one stack:**

```text
public/index.php (unified web entry)
    → bootstrap (Firehed; no DB yet)
    → TenantResolver (fail closed)
    → bind TenantContext (DI + OE_SITE_* dual-write)
    → modern routes | FallbackRouter → legacy

CLI: same resolver; --site required when multi-tenant
Secrets: out of sqlconf.php → options → factory/DBAL
Hub: authenticated default tenant only; ops-gated provision
Globals: strangler to TenantContext (G1→G5)
```

**Terminology:** **tenant** = isolation unit in new design; **site** = legacy path/param/id
only (`sites/`, `site_id`, `OE_SITE_DIR`, `OPENEMR_SITE`).

**Companion decision record:**
[multi-site-preservation-proposal.md](multi-site-preservation-proposal.md).

### 13.2 Master implementation roadmap

Work is ordered so **identity and proof** land before large UI or single-DB redesign.
Phases may be multiple PRs; **do not reorder 1–2 behind 3–6**.

| Wave | Phase / stage | Deliverables | Primary refs | Security IDs |
|---|---|---|---|---|
| **0 Docs** | Phase 0 | This note + formal proposal; hub links | §1–§12; proposal | — |
| **1 Identity** | Phase 1 + G1 + FC T2 | `TenantResolver` slices **1a–1c** (1d–1e follow); container bind; dual-write `OE_SITE_*` | §5.7, §5.8 G1, §5.3.1 T2 | I-1–I-5, E-4 |
| **2 Proof** | Phase 2 | ≥2 tenants automated tests through FC; CLI fail closed; no cross-tenant I/O | §5.7.8, §5.9.6 | I-*, D-5 |
| **3 Secrets** | Phase 3 | Credentials resolver; installer no clear-text pass; per-tenant secrets; #15423 guard; factory socket parity or host/port constraint | §5.2.1, §6.3, D-* | D-2–D-6, F-4 |
| **4 Control plane** | Phase 4 | Authenticated hub; CSRF; ops-gated create/clone; audit | §6.4, C-* | C-1–C-5 |
| **5 DI hygiene** | Phase 5 + G2–G3 | Services take `TenantContext`; facades; stop new bag tenant reads | §5.8 | E-4, I-4 |
| **6 Entry default** | FC T3–T5 | Default FC on new installs; shrink fallback; detect bypass | §5.3.1 | E-1–E-2 |
| **7 Globals cleanup** | G4–G5 | Thin globals tenant block; deprecate bag keys | §5.8 | — |
| **8 Optional** | Phase 6 ADR only | Single-DB multi-tenant — **after** waves 1–2; new ADR | §4 P9, Phase 6 | Re-spec D-1; keep I/F |

**Parallelism:** After wave 1 has started, waves 3 and 4 may proceed in parallel if staffed.
Wave 6 (default FC) **must not** precede wave 1 T2 on multi-tenant hosts.

**Validation:** Docker (CI/maintainer parity) **and** local multi-tenant web+DB (TCP and/or
socket as claimed). Phase 0 needs no runtime proof.

**Ownership (non-binding):** resolver/tests with FC/Docker maintainers; credentials + hub
with multi-tenant operators/implementers. Without owners, the feature still dies by neglect.

### 13.3 Definition of done (program)

| Milestone | Done when |
|---|---|
| **Phase 0** | Maintainers accept/amend proposal; docs on `master` |
| **MVP modernization** | Waves 1–2 green on CI; no known split-brain on FC path |
| **Security baseline** | Waves 3–4 landed; hub not unauthenticated; no new clear-text sqlconf passwords |
| **DI baseline** | Wave 5: new `src/` tenant code uses `TenantContext`; bag not authority |
| **FC default** | Wave 6: multi-tenant deploys documented on unified entry with T2 |
| **Single-DB** | Only if separate ADR accepted after MVP |

### 13.4 Immediate next actions (after ratification)

1. Open tracking issue(s) for waves 1–2 with §5.7 slices 1a–1c checklist.
2. Assign owners; link #15359 / #11387 so site detection stays one design.
3. Add failing two-tenant FC tests first where practical (test-first for I-1–I-4).
4. Pilot opt-in FC (T1) on single-tenant, then multi-tenant with T2.
5. Schedule Phase 3 factory socket decision (parity vs host/port constraint).

---

*When maintainers accept this direction, mark the status line ratified, link the tracking
issue, and keep phase notes honest against merged work. An architecture doc that drifts from
the code is worse than none.*
