# Multi-site and tenant isolation

Part of the [OpenEMR architecture docs](README.md).

> **Status: proposed, not yet ratified.** This document is a formal proposal to
> *preserve tenant-isolation outcomes* that multi-site already delivers, while making
> multi-site safe with the DI container and front controller, secret-free on-disk DB config,
> and a possible future single-database multi-tenant path. Treat the **principles** as the
> durable part; concrete class and route names are illustrative until maintainers adopt the
> work.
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
| Connection object | `OpenEMR\BC\DatabaseConnectionOptions::forSite($siteDir)` — already supports **host+port XOR unix socket**, SSL CA/client certs under `documents/certificates/`, password redaction in `__debugInfo` |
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

---

## 5. Target architecture

### 5.1 Request path (web)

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

### 5.2 Tenant context (conceptual API)

Introduce an explicit, injectable context (names illustrative):

- `TenantId` — validated non-empty string identifier (directory-safe).
- `TenantContext` — id, site directory path, documents root, install state.
- `TenantRegistry` — lists configured tenants; used by hub admin and resolvers.
- No service reaches into `$_GET['site']` or raw session keys for **authorization
  boundaries**; session may *confirm* the tenant after login but must match the resolved one.

This is the seam that later allows "TenantId → connection name / row scope" without rewriting
callers. **Centralizing this is valuable even if multi-site were later deprecated** (same
point as in #11387 / community discussion).

### 5.3 Database configuration without passwords on disk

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

**Guard for global env DB settings:** any feature that injects database settings from the
environment ([#15423](https://github.com/openemr/openemr/issues/15423) and successors) must
**fail closed on multi-site** unless settings are clearly keyed per site. Shipping
process-global DB env that rewires every tenant to one database is a release blocker for
multi-site compatibility.

### 5.4 Hub administration (core-shaped)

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

### 5.5 Sessions, cookies, and workers

- Session binding must include tenant identity so a session issued for tenant A cannot be
  accepted as tenant B by swapping query parameters alone.
- Shared Redis / session backends are allowed if **key prefix = tenant** (or separate
  logical stores); never one undifferentiated session pool across tenants.
- Hub admin session is default-tenant only, with privilege revalidation.
- **CLI / cron:** require `--site` (or equivalent) when multiple sites exist (P10).

### 5.6 Alignment with existing BC pieces

| Existing | Role under this proposal |
|---|---|
| `DatabaseConnectionOptions` | Keep; feed passwords from resolver; socket/TCP unchanged |
| `ServiceContainer::getSiteInstallState()` | Read install marker from descriptor; still per site dir |
| `SiteSetupListener` | Prior art for API site resolution; converge on shared resolver |
| `FallbackRouter` | Routes to legacy files; must not be blamed for site selection |
| `bootstrap.php` | Stays DB-free; tenant bound after bootstrap per SAPI |
| `OPENEMR_SITE` | Valid for **single-tenant process** / explicit worker; not a silent substitute for request resolution on multi-tenant web |

---

## 6. Phased delivery (strangler)

Phases are independently shippable. **Order reflects community consensus:** shared resolver
and multi-site tests **before** large hub UI or single-DB work; credentials and authenticated
admin are parallel security tracks.

### Phase 0 — Document and freeze anti-patterns (this document)

- Land under `docs/architecture/`; link from the architecture hub.
- No runtime change required.
- **Docs PRs may refine this text without implementing runtime phases.**

### Phase 1 — One site resolver + fail closed (highest leverage)

- Implement a **single** site/tenant resolution API used by web (including front controller),
  API (`SiteSetupListener` convergence), portal, CLI, and container entrypoints.
- Eliminate unsafe silent fallback to `default` on multi-site.
- Bind resolved tenant into the DI container so new code cannot disagree with legacy.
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
- Support TCP and unix socket descriptors equally.
- Document and, where installer-assisted, encourage **DB user per site**.
- Guard process-global env DB settings on multi-site
  ([#15423](https://github.com/openemr/openemr/issues/15423)).
- BC: if legacy `sqlconf.php` still contains `pass`, accept with deprecation for a published
  window, then refuse for **new** installs.
- Tests: isolated resolver precedence; installer write tests assert secrets are absent from
  artifacts.

### Phase 4 — Authenticated hub (replace unauthenticated `admin.php` surface)

- Real login against **default** tenant ACL.
- Ops env (or equivalent) gates for setup / clone; migrate off source-edited
  `$allow_multisite_setup` / `$allow_cloning_setup` when ready.
- Prefer routes on the front controller; strangler-shim `admin.php` to redirect or stay
  disabled-by-default with auth if temporarily kept.
- Thin legacy `setup.php` toward controller + installer service (may span releases).

### Phase 5 — `TenantContext` adoption in services

- New services take `TenantContext` or a tenant-bound connection factory — not ad-hoc path
  strings in business logic.
- Flysystem locations always from tenant-bound `ManagerInterface`.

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

## 7. Security and compliance notes

- **Credential hygiene:** backups of `sites/` must no longer be equivalent to a password dump.
- **Key material:** losing `sites/<id>/documents/` still loses drive keys; operators must
  persist that tree ([subsystems.md](subsystems.md)). That requirement does not change.
- **Privileged DB** (`secure_sqlconf.php` / priv-db HOWTO) should follow the same "no
  password on disk" rule when next touched.
- **Shared PHP risk:** acknowledge container-per-site is stronger isolation; multi-site
  mitigations are least-privilege DB users, secret hygiene, fail-closed resolution, hub auth.
- **Audit:** hub actions that create tenants or read cross-tenant status should emit audit
  events after successful commit (see `AGENTS.md` audit-in-transaction guidance).
- **Certification:** multi-site does not remove US Core / SMART obligations per tenant API
  base URL; treat each tenant's OAuth keys as part of that tenant's trust root
  ([compliance.md](compliance.md)).

---

## 8. Decision gate (authors and reviewers)

When a change touches multi-site or tenancy:

- **New code reading site id?** → shared resolver / validated tenant id — no unsafe
  coalesce to `'default'`.
- **DI / container DB connection?** → bound to request- or CLI-resolved tenant, not a stale
  process-wide default on multi-site web.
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

## 9. Open questions for maintainers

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

*(CLI `--site` when multiple sites exist is no longer an open product question — it is P10.)*

---

## 10. References (code, docs, and tracking)

| Topic | Location |
|---|---|
| Front controller | `public/index.php`, `bootstrap.php`, `src/BC/FallbackRouter.php`, [front-controller.md](front-controller.md) |
| DB options / socket | `src/BC/DatabaseConnectionOptions.php` |
| Installer write | `library/classes/Installer.class.php` → `write_configuration_file()` |
| Site install state | `src/BC/ServiceContainer::getSiteInstallState()` |
| DI DB wiring | `config/database.php`, `config/env.php` (`OPENEMR_SITE` FIXME) |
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
| Architecture proposal PR | [#15980](https://github.com/openemr/openemr/pull/15980) |

---

## 11. Reviewer checklist (Phase 0 docs)

- [ ] Principles P1–P10 are acceptable as project direction (or list objections).
- [ ] Diagnosis accepted: **DI / `OPENEMR_SITE` split** is the primary FC-era bug; routing is
      not inherently incompatible with multi-site.
- [ ] Phase order accepted: **resolver + two-site tests first**; credentials + hub auth next;
      single-DB last / separate ADR.
- [ ] Phase 0 is docs-only.
- [ ] Current-state table matches master (hub gate, setup flags, `DatabaseConnectionOptions`).
- [ ] Hub architecture is "minimal authenticated core," not a mandate to import product UIs.
- [ ] Socket **and** TCP/RDS are both first-class; env DB settings are **per-site** on multi-site.
- [ ] CLI `--site` required when multiple sites exist (P10).
- [ ] Shared-process security limitation is acknowledged without abandoning hardening.
- [ ] Architecture hub routing table / decision gate / front-controller cross-link are
      consistent.
- [ ] Related issues (#11387, #15359, #14359, #15423, #11370) are correctly cited.

---

*When maintainers accept this direction, mark the status line ratified, link the tracking
issue, and keep phase notes honest against merged work. An architecture doc that drifts from
the code is worse than none.*
