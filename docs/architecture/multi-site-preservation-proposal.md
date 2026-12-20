# Formal proposal: Preserve multi-site architecture (with modernization)

| Field | Value |
|---|---|
| **Document type** | Architecture decision proposal (Phase 0) |
| **Status** | Proposed — awaiting maintainer ratification |
| **PR** | [#15980](https://github.com/openemr/openemr/pull/15980) |
| **Technical companion** | [multi-site.md](multi-site.md) (full principles, DI analysis, phase detail) |
| **Related** | [#11387](https://github.com/openemr/openemr/issues/11387), [#15359](https://github.com/openemr/openemr/issues/15359), [#14359](https://github.com/openemr/openemr/pull/14359), [#15423](https://github.com/openemr/openemr/issues/15423), [#11370](https://github.com/openemr/openemr/issues/11370) |
| **Community** | [Saving Multi-Site from deprecation](https://community.open-emr.org/t/saving-multi-site-from-deprecation/27299) |
| **Runtime impact of this docs set** | **None** — documentation and direction only |

---

## 1. Decision requested

Maintainers are asked to **accept or reject** the following strategy:

1. **Do not deprecate multi-site** solely because of the front controller or DI migration.
2. **Do not freeze multi-site as-is** (clear-text passwords, unauthenticated hub when enabled, silent `default` fallbacks, process-wide `OPENEMR_SITE`).
3. **Preserve tenant-isolation outcomes** (separate clinical data, documents, keys, and DB identity per site) via a **strangler modernization** program.
4. **Sequence work** as: shared fail-closed site resolver + two-site tests → credentials out of `sqlconf.php` + env guards → authenticated hub → optional later single-DB ADR.
5. **Align DI** with [`config/README.md`](../../config/README.md): constructor injection; no globals/locators inside container services; tenant bound **after** bootstrap, into the Firehed graph.

A **yes** ratifies:

- [multi-site-preservation-proposal.md](multi-site-preservation-proposal.md) as the **decision record**, and
- [multi-site.md](multi-site.md) as the **living technical architecture note**.

It does **not** by itself schedule implementation PRs or assign owners (see §9).

A **no** should state the preferred alternative (e.g. deprecate on a dated timeline,
container-per-site only, or a different phase order) on [#15980](https://github.com/openemr/openemr/pull/15980)
or [#11387](https://github.com/openemr/openemr/issues/11387).

### How to read the two docs

| Document | Audience | Contents |
|---|---|---|
| **This file** | Maintainers deciding yes/no | Decision, summary, strategy, roadmap, P1–P11, asks |
| **[multi-site.md](multi-site.md)** | Implementers / reviewers of later PRs | Current-state tables, DI deep dive (§5), phase mechanics, decision gate |

---

## 2. Executive summary

OpenEMR multi-site lets many practices share **one code tree** and **one upgrade/patch cadence**, each with `sites/<id>/`, its own database, documents, and crypto material. That operational model is still used in production. Replacing it with **one container (or install) per clinic** can improve process isolation but **multiplies** ops cost for small multi-clinic hosts.

**Terms:** In this program, **tenant** is the durable isolation unit. Today a tenant is implemented as a **site** (`sites/<site_id>/` + database + keys). “Site” remains the on-disk and URL term; “tenant” is used when describing outcomes that must survive a future single-DB design.

Modernization (front controller, Firehed PSR-11 container, less global state) exposed real multi-site defects. The critical defect is **not** that `FallbackRouter` cannot route multi-site traffic. It is that **new DI code picks the site from process environment `OPENEMR_SITE` (default `default`)** while **legacy code picks the site from the request/session**. New and old code can therefore touch **different tenants** in one request.

**Preservation strategy:** keep multi-site as a supported architecture; fix the seams; harden security; prove behavior with tests; defer single-database multi-tenancy.

**Success after Phase 0 (docs only):** maintainers have accepted or clearly amended the strategy; operators know multi-site is not silently abandoned; implementers have a single technical guide ([multi-site.md](multi-site.md)).

**Success after Phases 1–2 (minimum viable modernization):** one resolver; no silent cross-tenant attach on multi-site; automated two-site tests including front-controller paths; DI and legacy agree on the active site for a request.

---

## 3. Problem statement (why “save” is not “keep forever unchanged”)

### 3.1 What multi-site delivers today

- One application install, many `sites/<site_id>/` trees.
- Per-site DB config (`sqlconf.php`), documents, OAuth/crypto keys.
- Hub entry for listing sites (`admin.php`, off by default).
- Setup/clone gated by source flags in `setup.php`.

### 3.2 Why deprecation is being discussed

- Perceived conflict with front controller / containers.
- Maintenance cost and shared-process security limits.
- Fragile site selection and historical wrong-site bugs (e.g. background services, [#14359](https://github.com/openemr/openemr/pull/14359)).
- Incomplete DI integration (`config/README.md`: container not fully integrated).

### 3.3 Correct diagnosis

| Claim | Assessment |
|---|---|
| “Front controller cannot support multi-site” | **Overstated.** FC routes URL → file; legacy bootstrap can still select site. |
| “DI / `OPENEMR_SITE` disagrees with request site” | **Accurate.** Primary FC-era hazard. |
| “Shared PHP is weaker isolation than one container per site” | **Accurate.** Must be stated honestly. |
| “Silent fallback to `default` is dangerous” | **Accurate.** Fail closed. |
| “Clear-text passwords in `sqlconf.php` are unacceptable long-term” | **Accurate.** |
| “Unauthenticated `admin.php` when enabled is unacceptable” | **Accurate.** |

### 3.4 Cost of pure deprecation

Deprecation does not delete work; it **moves** multi-clinic operations onto separate installs/containers and onto operators least able to absorb duplicated upgrades, backups, and patching—unless the project also ships a first-class multi-tenant replacement (it has not).

**Telemetry ([#11370](https://github.com/openemr/openemr/issues/11370))** should inform any deprecation decision; usage is still poorly quantified.

---

## 4. Strategy: preserve outcomes, modernize mechanisms

### 4.1 Outcomes to preserve

- Distinct **tenant** identity per clinic (today: site id + directory + database).
- Isolated **clinical data**, **documents**, and **key material** per tenant.
- **One code tree** upgrade/patch for all tenants on that install.
- Ability to run **many tenants** without one container per clinic (optional ops model, not the only model).

### 4.2 Mechanisms that must change

- **One shared site/tenant resolver** for web, API, portal, CLI, containers (converge `globals.php`, `SiteSetupListener`, `OPENEMR_SITE`).
- **Fail closed** — no unsafe `?? 'default'` on multi-site.
- **Bind resolved tenant into the Firehed container** before site-scoped services open DB or files (`DatabaseConnectionOptions`, Flysystem `Manager`, etc.).
- **Passwords out of `sqlconf.php`**; socket **or** TCP/RDS; **per-site** secrets; DB user per site as ops practice; guard global env DB settings ([#15423](https://github.com/openemr/openemr/issues/15423)).
- **Legacy openers:** treat `DatabaseConnectionFactory` (ADODB/mysqli/DBAL from options) as
  the hot path most of the app still uses — credentials feed **options**, then the factory;
  finish **unix-socket parity** on ADODB/mysqli (today only DBAL/`toDbalParams()` is complete),
  or document host/port-required until then. No new factory call sites (`@deprecated`).
- **Required `--site`** (or equivalent) for CLI/cron when multiple sites exist.
- **Authenticated hub** on `default` (replace unauthenticated enabled `admin.php`).
- **Two-site automated tests**, including front-controller paths.
- New services: **constructor DI only** per [`config/README.md`](../../config/README.md).

### 4.3 Mechanisms that stay (until a later ADR)

- **One database per tenant** as the supported isolation mechanism.
- **Per-tenant document/key roots** under site storage (or Flysystem with tenant prefix).
- Single-site installs remain the simple default.

### 4.4 Explicit non-goals (this program)

- Porting product-fork admin UIs into core as-is.
- Big-bang rewrite of all of `setup.php` in one PR.
- Claiming multi-site equals container-grade isolation.
- Implementing single-DB multi-tenant before resolver + tests land.

---

## 5. Target architecture (one page)

```
Request or CLI argv
        │
        ▼
bootstrap.php          # Firehed container; NO DB, NO session, NO site yet
        │
        ▼
TenantResolver         # ONE implementation; fail closed on multi-site
        │
        ├─ bind TenantContext into container (site-scoped DB, FS, …)
        ├─ align OE_SITE_DIR / session for legacy
        │
        ├─ modern routes / controllers (constructor DI)
        │
        └─ FallbackRouter → legacy script (same tenant, no re-pick)
```

**DI worlds today that must stop disagreeing:**

1. Firehed + `OPENEMR_SITE` env  
2. Legacy `globals.php` + request/session  
3. `ServiceContainer` + `OE_SITE_DIR`  

**DB open path (most of the app today):**

`sqlconf.php` → `DatabaseConnectionOptions::forSite()` → `DatabaseConnectionFactory`
(`createAdodb` / `createMysqli` / `createDbal`) or Firehed DBAL. Factory does **not** pick
the site; wrong tenant upstream still yields wrong DB. Socket support is incomplete on
ADODB/mysqli — see [multi-site.md §5.2.1](multi-site.md).

Detail: [multi-site.md §5](multi-site.md) and [config/README.md](../../config/README.md).

**Front controller:** preferred new web doorway; **not** the enemy of multi-site.  
**Hub:** authenticated, `default` tenant only, ops-gated provisioning.

### 5.1 Transition: FC as unified multi-tenant web entry

When the front controller is activated, **every** browser request for every site on the
install should enter **`public/index.php`**, then bind tenant, then route:

```text
web server → public/index.php → bootstrap (Firehed) → TenantResolver
          → bind container + OE_SITE_DIR → modern route | FallbackRouter → legacy
```

| Stage | Meaning |
|---|---|
| **T1 Opt-in FC** | Rewrites/docroot to `public/` on pilot hosts |
| **T2 Resolver on FC** | **Required before multi-site default FC** — no env-only site for web |
| **T3 Default FC** | New installs/Docker default to unified entry |
| **T4 Shrink fallback** | Hub and new UI as FC routes; fewer `require` legacy scripts |
| **T5 Detect bypass** | Hardened deploys flag or block non-FC doorways |

Do **not** turn FC on by default for multi-site without T2. Full sequence, fail-closed rules,
and exit criteria: [multi-site.md §5.3.1](multi-site.md).

### 5.2 TenantResolver implementation (Phase 1)

Phase 1 is not a vague “fix site detection.” It is a concrete resolver + bind path:

| Piece | Role |
|---|---|
| **TenantId / TenantContext / Registry** | Validated id, paths, install state; list configured sites |
| **TenantResolver** | SAPI-agnostic algorithm; adapters for web / API / CLI |
| **Bind** | Firehed site-scoped services + legacy `OE_SITE_DIR` before FallbackRouter |
| **Fail closed** | Multi-site missing/unknown/conflicting site → error, never silent `default` |
| **Slices** | 1a pure resolve+tests → 1b FC+legacy align → 1c container bind → 1d CLI → 1e API |

Full algorithm, precedence, testing matrix, and non-goals:
[multi-site.md §5.7](multi-site.md).

### 5.3 Legacy globals → `TenantContext`

Prefer **tenant** in new design language; keep **site** only for legacy paths/params
(`sites/`, `site_id`, `OE_SITE_DIR`).

| Stage | Action |
|---|---|
| **G1** | Dual-write: resolver binds `TenantContext` **and** mirrors `OE_SITE_*` / session for old readers (Phase 1) |
| **G2** | Facades prefer context; forbid new bag reads for tenant identity in `src/` |
| **G3** | Services take `TenantContext` via constructor (Phase 5) |
| **G4–G5** | Thin `globals.php` tenant block; deprecate/remove bag tenant keys |

`TenantContext` replaces ambient tenant identity — it is **not** a second globals bag.
Detail: [multi-site.md §5.8](multi-site.md).

---

## 6. Implementation roadmap (master)

Canonical detail: [multi-site.md §13](multi-site.md) and phased §7. Summary wave view:

| Wave | Focus | Must land |
|---|---|---|
| **0** | Docs / ratification | This proposal + tech note |
| **1 Identity** | `TenantResolver` 1a–1c, DI bind, `OE_SITE_*` dual-write, FC T2 | Before multi-tenant default FC |
| **2 Proof** | ≥2-tenant FC/CLI automated tests | No cross-tenant I/O |
| **3 Secrets** | Credentials out of sqlconf; env guards; factory socket parity or host/port constraint | D-* / F-4 |
| **4 Hub** | Authenticated default-tenant hub; CSRF; ops-gated provision; audit | C-* |
| **5 DI hygiene** | Services use `TenantContext`; stop new bag tenant reads (G2–G3) | E-4 |
| **6 FC default** | T3–T5 default entry + shrink fallback | After wave 1 T2 |
| **7 Globals cleanup** | G4–G5 deprecate bag tenant keys | Later |
| **8 Optional** | Single-DB multi-tenant **ADR only after waves 1–2** | P9 |

**Ordering rules:** waves 1–2 before 3–6 redesigns; wave 6 must not precede wave 1 on
multi-tenant hosts; 3 and 4 may parallel after 1 starts.

**Validation:** Docker + local multi-tenant web/DB. **Phase 0:** docs only.

**Out of scope until a wave owns it:** full `setup.php` rewrite; product-fork admin ports;
single-DB schema without ADR.

**Ownership (non-binding):** resolver/tests ↔ FC/Docker maintainers; credentials/hub ↔
multi-tenant implementers. No owners ⇒ neglect deprecation still wins.

---

## 7. Security and isolation requirements (summary)

Full normative catalog (MUST/SHOULD/MAY): [multi-site.md §5.9](multi-site.md).

**Posture:** supported multi-tenant = shared code/runtime, **separate** data/keys/sessions;
hard isolation (separate containers/instances) when tenants are mutually hostile.

| Domain | Core requirements (abbrev.) |
|---|---|
| **Identity** | One `TenantContext` before I/O; fail closed; no silent default; DI and legacy agree; CLI requires explicit tenant when multi-tenant |
| **Database** | One DB per tenant (until Phase 6 ADR); DB user per tenant SHOULD; no clear-text passwords in PHP config; no global env DSN for all tenants; factory uses bound options |
| **Files / keys** | Tenant-scoped documents; per-tenant crypto/OAuth roots; shared object store only with enforced prefix/bucket isolation |
| **Session / cache** | Partition by tenant; Redis key prefix or equivalent |
| **Hub** | Authenticated default-tenant ACL; CSRF; ops-gated provision; audit cross-tenant admin |
| **Entry** | FC unified entry when activated; no new ambient globals for tenant id in `src/` |

**Non-requirements:** one PHP process is not hostile multi-tenant SaaS isolation; arbitrary
code execution in the shared tree can still cross tenants — use hard isolation then.

**Phase map:** resolver → I-*; credentials → D-*/F-4; hub → C-*; TenantContext strangler →
durable E-4; FC T-stages → E-1/E-2.

---

## 8. Principles (ratification checklist)

Maintainers ratifying this proposal accept:

| ID | Principle |
|---|---|
| P1 | Isolation outcomes are required; mechanisms may evolve |
| P2 | Fail-closed tenant resolution; one shared resolver |
| P3 | Hub is `default` only; authenticated |
| P4 | Provisioning is ops-gated (not clinic UI toggle / permanent source edit) |
| P5 | No DB passwords in site PHP config; per-site secrets; TCP and socket (options + all live openers, including factory) |
| P6 | Socket XOR host+port |
| P7 | New surfaces prefer `public/index.php`; FC routes, resolver selects tenant |
| P8 | Per-tenant trust roots until a deliberate shared-store design |
| P9 | Single-DB multi-tenant only via later ADR after resolver+tests |
| P10 | Multi-site CLI/cron requires explicit `--site` (or equivalent) |
| P11 | Container services follow `config/README.md` constructor DI |

Full text: [multi-site.md §4](multi-site.md).

---

## 9. Asks of the community and maintainers

**Maintainers**

- [ ] Accept / reject / amend this strategy (comment on [#15980](https://github.com/openemr/openemr/pull/15980)).
- [ ] Confirm phase order (resolver + tests first).
- [ ] Confirm DI diagnosis (`OPENEMR_SITE` vs request) vs FC routing.
- [ ] Name owners or willing co-owners for Phases 1–4.
- [ ] Defer deprecation until telemetry and/or Phase 1 attempt completes or explicitly fails.

**Operators / implementers**

- [ ] Report multi-site usage on [#11387](https://github.com/openemr/openemr/issues/11387) or the [forum thread](https://community.open-emr.org/t/saving-multi-site-from-deprecation/27299) (site count, version, bare metal vs containers).
- [ ] Volunteer test capacity for two-site FC scenarios.

---

## 10. Final summary and recommendation

### Final summary

OpenEMR should **keep multi-tenant installs** (today: multi-site) as a supported architecture
and **modernize** them: one fail-closed `TenantResolver`, Firehed bind + legacy dual-write,
unified FC entry (`public/index.php`) with T2 before default-on multi-tenant, secrets out of
`sqlconf.php`, factory/options socket honesty, authenticated hub, and strangler from
`OE_SITE_*` globals to `TenantContext`. Prefer **tenant** in new language; **site** only for
legacy ids/paths.

The front controller is a **unified entry**, not a reason to delete multi-tenant support. The
DI/`OPENEMR_SITE` split is the defect to fix first (waves 1–2).

Security: shared process is weaker than one container per tenant; application controls
(§5.9 / §7) still **MUST** prevent accidental cross-tenant access. Hostile tenants need hard
isolation.

### Recommendation

**Accept** this proposal and [multi-site.md](multi-site.md) as the living guide. Track waves
1–2 immediately after merge; defer single-DB to a later ADR.

**If rejected**, record the alternative and sunset timeline on
[#11387](https://github.com/openemr/openemr/issues/11387) so operators can plan.

**Immediate post-ratification actions:** tracking issues for resolver slices 1a–1c; owners;
failing two-tenant FC tests; pilot T1 then T2; Phase 3 socket decision.

---

## 11. Document control

| Version | Date | Notes |
|---|---|---|
| 0.1 | 2026-12-07 | Initial architecture note in #15980 |
| 0.2 | 2026-12-19 | Community feedback (Padgett et al.): DI diagnosis, phase order, CLI `--site` |
| 0.3 | 2026-12-20 | DI architecture analysis (§5 of multi-site.md); `config/README.md` cross-link |
| 0.4 | 2026-12-20 | This formal decision proposal |
| 0.5 | 2026-12-20 | Clarity pass: doc roles, tenant/site terms, success criteria, phase parallelism |
| 0.6 | 2026-12-20 | Explicit `DatabaseConnectionFactory` legacy path, socket gaps, Phase 3 criteria |
| 0.7 | 2026-12-20 | FC unified multi-tenant entry transition (T1–T5) |
| 0.8 | 2026-12-20 | TenantResolver implementation strategy (§5.7) |
| 0.9 | 2026-12-20 | Legacy globals → TenantContext migration (§5.8) |
| 1.0 | 2026-12-20 | Security and isolation requirements catalog (§5.9) |
| 1.1 | 2026-12-20 | Final summary + master implementation roadmap (§13 / proposal §6–§10) |

*When ratified, update Status to “Accepted”, link the accepting comment or issue decision, and keep [multi-site.md](multi-site.md) as the living engineering guide.*
