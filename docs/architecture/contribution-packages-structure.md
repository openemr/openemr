# RFC companion: directory structure and integration points

**Status:** Companion to the GitHub RFC *front-controller contribution packages (routes, DI, enable file)*.  
**Audience:** OpenEMR maintainers and module authors reviewing the spike.  
**Related:** [contribution-packages.md](contribution-packages.md) (author quickstart), [RFC submission plan](#), upstream `docs/architecture/` (target layered design), module overhaul discussion (#9981).

**Vocabulary note:** This document uses **contribution package** for the long-term concept. The spike code still uses the namespace `OpenEMR\Plugin` and the word “plugin” in filenames. Maintainers may rename to `Module` / `Extension` without changing the seams below.

---

## 1. Purpose of this document

The RFC states *why* and *what*. This companion states *where files live* and *which core hooks they touch*, so reviewers can map the proposal onto the tree without reading the entire spike.

---

## 2. System context (where packages sit)

```text
openemr/                          # install root
├── public/index.php              # FRONT CONTROLLER (integration point A)
├── bootstrap.php                 # DI container boot; no DB (integration point B)
├── config/                       # core Firehed definitions (integration point C)
│   ├── app.php                   # installRoot, webRoot
│   ├── env.php                   # OPENEMR_SITE, LOG_LEVEL, …
│   ├── psr.php
│   ├── services.php              # wires PrimaryRouter, PluginRegistry, …
│   └── README.md
├── src/
│   ├── Plugin/                   # contribution contracts + registry (core)
│   ├── Http/                     # PrimaryRouter, middleware, core canaries
│   ├── BC/FallbackRouter.php     # legacy path include (unchanged role)
│   ├── Core/                     # ModulesApplication, events, …
│   └── Controllers/              # modern core UI controllers (existing)
├── sites/
│   └── {tenant}/
│       └── plugins.enabled.php   # enable list (integration point D)
├── interface/modules/
│   ├── custom_modules/           # TRANSITIONAL home for in-tree packages
│   │   └── oe-module-*/          # contribution package (see §3)
│   └── zend_modules/             # Laminas modules (separate strangler track)
├── apis/                         # REST/FHIR dispatch (parallel HTTP surface)
└── tests/Tests/Isolated/
    ├── Plugin/                   # registry, routes, enable file
    └── Http/                     # PrimaryRouter
```

**Long-term preferred home for third-party packages** (per CONTRIBUTING): Composer packages outside `interface/modules/`, still registering the same contribution interface and enable-file entries. The seams do not require `custom_modules` forever.

---

## 3. Contribution package directory structure

### 3.1 Canonical layout (target)

```text
oe-module-{id}/                    # or Composer package root
├── plugin.json                    # id, entry class, psr-4 (transition metadata)
├── composer.json                  # type openemr-module; PSR-4 autoload
├── info.txt                       # Module Manager display name (if MM used)
├── version.php                    # module version (if MM used)
├── table.sql                      # initial schema
├── sql/                           # versioned upgrades only
│   └── x_y_z-to-a_b_c_upgrade.sql
├── ModuleManagerListener.php      # install/enable/disable/uninstall + enable-file sync
├── openemr.bootstrap.php          # events only — no HTTP router
├── acl/                           # optional ACL setup/remove
├── config/
│   ├── routes.php                 # declarative HTTP routes (required for FC HTTP)
│   └── services.php               # optional Firehed-style DI definitions
├── src/
│   ├── {Name}Plugin.php           # implements PluginInterface (entry)
│   ├── Http/
│   │   └── Controllers/           # Request → Response; constructor DI
│   ├── Application/               # optional use-cases / application services
│   ├── Services/                  # domain services (no globals for deps)
│   ├── Infrastructure/            # optional adapters (HTTP clients, storage)
│   ├── EventSubscriber/           # optional; or register from Bootstrap
│   └── Exception/                 # package-scoped exceptions
├── templates/                     # Twig (extend project base patterns)
├── public/
│   └── assets/                    # js/css/img only long-term
│       ├── css/
│       └── js/
├── tests/                         # package-local and/or core isolated tests
└── (legacy only, strangler)
    ├── public/index.php           # DELETE when routes fully on FC
    ├── moduleConfig.php           # thin bridge to DI controller if needed
    └── setup.php
```

### 3.2 What must not live in a modern package

| Anti-pattern | Why |
|--------------|-----|
| Private `Router` matching full `REQUEST_URI` + `$webroot` | Second front controller |
| Controllers constructed with `new` and pulling `$GLOBALS` for services | Breaks DI and tests |
| Domain SQL in Twig or controllers | Violates layered architecture |
| Stable mobile URLs under `interface/modules/custom_modules/...` | Install-layout fragile |
| `require globals.php` inside services | Couples domain to legacy boot |
| Core `use OpenEMR\Modules\...` for business logic | Breaks module/core boundary |

### 3.3 File responsibilities (package)

| Path | Responsibility | Integration |
|------|----------------|-------------|
| `plugin.json` | id, entry FQCN, optional psr-4 map | Read by `PluginAutoloader` / future Composer installer |
| `{Name}Plugin.php` | Implements contribution contract | Instantiated by `PluginRegistry` |
| `config/routes.php` | Returns list of route arrays | Loaded by `PluginRegistry::routeDefinitions()` |
| `config/services.php` | Firehed-style definitions | Future: merged at container compile; spike may zero-arg controllers |
| `openemr.bootstrap.php` | Register event subscribers only | Included by `ModulesApplication` when module active |
| `ModuleManagerListener.php` | Schema lifecycle + **write/remove enable-file row** | Module Manager actions |
| `table.sql` / `sql/*` | Install and upgrades | Existing MM / sql_upgrade conventions |
| `public/assets/*` | Static assets | Served as static files; not PHP entry |
| `public/index.php` | Legacy UI only during strangler | `FallbackRouter` path include |

### 3.4 Example `plugin.json`

```json
{
  "id": "example",
  "name": "Example contribution package",
  "class": "OpenEMR\\Modules\\Example\\ExamplePlugin",
  "version": "0.1.0",
  "autoload": {
    "psr-4": {
      "OpenEMR\\Modules\\Example\\": "src/"
    }
  }
}
```

### 3.5 Example `config/routes.php`

```php
<?php
declare(strict_types=1);

use OpenEMR\Modules\Example\Http\Controllers\HealthController;

return [
    [
        'name' => 'example_health',
        'path' => '/_oe/example/health',
        'methods' => ['GET'],
        'controller' => HealthController::class,
        'auth' => 'none',
        'csrf' => false,
    ],
];
```

Path prefix `/_oe/{id}/...` is a **proposal** (bikeshed in RFC). Controllers must be invokable or expose `handle(ServerRequestInterface, array): ResponseInterface`.

---

## 4. Core tree: proposed directories and classes

### 4.1 `src/Plugin/` — contracts and discovery

```text
src/Plugin/
├── PluginInterface.php       # contribution contract
├── PluginAuth.php            # enum: session | oauth | none
├── RouteDefinition.php       # immutable route DTO + Symfony defaults
├── EnabledPluginsFile.php    # read/write sites/{tenant}/plugins.enabled.php
├── PluginAutoloader.php      # PSR-4 register from plugin.json / src/
└── PluginRegistry.php        # load enabled packages → RouteCollection
```

| Class | Role |
|-------|------|
| `PluginInterface` | Package entry: `id()`, `routesPath()`, `servicesPath()`, `subscribers()` |
| `RouteDefinition` | Validates path/methods; supplies `_controller`, `_auth`, `_csrf`, `_acl`, `_plugin` |
| `EnabledPluginsFile` | Tenant enable list I/O |
| `PluginRegistry` | DB-free discovery; builds Symfony `RouteCollection`; resolves install-relative paths |
| `PluginAutoloader` | Loads package classes without root `composer dump-autoload` |

### 4.2 `src/Http/` — front-controller dispatch

```text
src/Http/
├── PrimaryRouter.php
├── Middleware/
│   └── PluginAuthMiddleware.php
└── Controller/
    └── CoreHealthController.php    # GET /_oe/_core/health
```

| Class | Role |
|-------|------|
| `PrimaryRouter` | Match request against core + package routes; resolve controller; return PSR-7 response or `null` |
| `PluginAuthMiddleware` | Gate on `_auth` (spike: only `none` allowed; others 401) |
| `CoreHealthController` | Core canary proving FC path without DB |

### 4.3 Why not put this under `src/Modules/`?

Either name is fine. The spike used `Plugin` to avoid colliding with Laminas `ModulesApplication` and existing “module” UI language. **Upstream may prefer `OpenEMR\Module\Contribution\*`** or interfaces living in an external `openemr/module-interfaces` package (#9981). Directory placement should follow that decision; the integration points stay the same.

---

## 5. Integration points (numbered)

### A — Front controller (`public/index.php`)

**When:** every HTTP request that enters the FC.

**Behavior:**

1. `bootstrap.php` → container  
2. `$container->get(PrimaryRouter::class)->match($request)`  
3. If `ResponseInterface`: emit status/headers/body and **stop**  
4. Else `FallbackRouter::performLegacyRouting()` → `require` legacy file  

**Does not replace:** `apis/dispatch.php` REST/FHIR stack (parallel surface until unified).  
**Does not break:** unmatched legacy `interface/*.php` paths.

### B — Bootstrap (`bootstrap.php`)

**Constraints (already documented):** no DB, no session, no request-derived globals.

**Contribution discovery must obey that:** enable list is a **file** under the site directory (or a future Composer-generated PHP file), not `SELECT` from `modules` at boot.

**Future extension (not required for spike merge):** merge package `config/services.php` into container compile using the same enable list. Spike may still zero-arg-construct simple controllers as a temporary fallback when definitions are not compiled in.

### C — Container wiring (`config/services.php`)

Core registers (spike):

| Service id | Purpose |
|------------|---------|
| `EnabledPluginsFile` | Path = `{installRoot}/sites/{OPENEMR_SITE}/plugins.enabled.php` |
| `PluginRegistry` | `installRoot` + enable file + optional core `RouteDefinition[]` |
| `PluginAuthMiddleware` | Auth gate |
| `CoreHealthController` | Canary |
| `PrimaryRouter` | Registry + middleware + controller resolver closure |

Controller resolver policy (spike):

1. If container `has($class)` → `get($class)`  
2. Else if class exists → `new $class()` (zero-arg canaries only)  
3. Else fail closed  

Domain services must not receive the container.

### D — Tenant enable file (`sites/{tenant}/plugins.enabled.php`)

```php
<?php
declare(strict_types=1);

return [
    [
        'id' => 'example',
        'class' => OpenEMR\Modules\Example\ExamplePlugin::class,
        // Prefer install-relative paths (host/container portable):
        'path' => 'interface/modules/custom_modules/oe-module-example',
        // Absolute paths also accepted; registry rewrites host→install when needed
    ],
];
```

| Writer | When |
|--------|------|
| `ModuleManagerListener` enable | Upsert row |
| disable / unregister | Remove row |
| Future CLI `openemr:module:activate` | Same file (or generated equivalent) |

| Reader | When |
|--------|------|
| `PluginRegistry` | Each primary-router dispatch (cacheable per request) |

### E — Module Manager (transition)

Still the operator UX for install/enable/SQL.

**Additional duty:** keep enable file synchronized so FC discovery does not depend on DB at boot.

**Does not:** remain the HTTP root for new endpoints.

### F — Event system (`ModulesApplication` + Symfony dispatcher)

| Mechanism | Use |
|-----------|-----|
| `openemr.bootstrap.php` | Subscribe listeners when module is DB-active (today) |
| `PluginInterface::subscribers()` | Future: resolve listeners from container after FC boot matures |
| Core events (`MenuEvent`, encounter render, …) | UI injection without core naming package classes |

HTTP routes and UI events are **orthogonal** integration channels.

### G — REST / FHIR (`apis/`, `OEHttpKernel`, route finders)

**Parallel surface** for OAuth-scoped machine APIs.

RFC open question: some packages may contribute only via API finders; others via primary router UI routes; some both. The contribution interface can grow an `apiRoutes()` later without deleting `routes.php`.

Until primary-router OAuth is complete, **production machine traffic should prefer `/apis`**.

### H — Static assets and web server

- Package `public/assets/**` served as static files (FC returns `false` / server handles non-PHP).  
- PHP under package `src/` is **not** a public URL tree.  
- `.htaccess` / FC rewrite should send application routes through `public/index.php` (see `.htaccess.example`).

### I — Tests

```text
tests/Tests/Isolated/Plugin/     # enable file, RouteDefinition, PluginRegistry
tests/Tests/Isolated/Http/       # PrimaryRouter match / auth fail-closed / fallback null
```

No DB. Suitable for `phpunit-isolated`.

### J — Documentation touchpoints

| Doc | Role |
|-----|------|
| This file | Structure + integration map for RFC reviewers |
| [contribution-packages.md](contribution-packages.md) | Author-oriented quickstart |
| `config/README.md` | DI rules; short pointer to contribution packages |
| Future `docs/architecture/` subdoc | Official home if maintainers accept direction |

---

## 6. Request-time sequence (detail)

```text
1. Client GET /_oe/example/health
2. public/index.php
3. bootstrap.php → TypedContainerInterface
4. PrimaryRouter::match(ServerRequest)
   4a. PluginRegistry::routeCollection()
       - read sites/{tenant}/plugins.enabled.php
       - resolve each path against installRoot
       - load PluginInterface, require config/routes.php
       - merge core canary routes
   4b. Symfony UrlMatcher
   4c. PluginAuthMiddleware (defaults from RouteDefinition)
   4d. Resolve controller (container or zero-arg)
   4e. __invoke/handle → ResponseInterface
5. Emit response OR
6. FallbackRouter → legacy script include
```

Failure policy:

- Missing/broken package: log, skip package, do not fatal the FC.  
- Unknown route: `null` → fallback.  
- Incomplete auth mode: **401**, not silent allow.

---

## 7. URL and namespace conventions

| Kind | Convention | Example |
|------|------------|---------|
| Package id | kebab-case slug | `derm-ai` |
| HTTP path | `/_oe/{id}/...` (proposed) | `/_oe/derm-ai/health` |
| Core canary | `/_oe/_core/...` | `/_oe/_core/health` |
| PHP namespace | `OpenEMR\Modules\{Name}\` (transition) | `OpenEMR\Modules\DermAi\` |
| Route name | `{id}_{action}` snake | `derm_ai_health` |
| Enable path | install-relative | `interface/modules/custom_modules/oe-module-derm-ai` |

Composer packages later may use vendor namespaces (`Acme\OpenEMR\Modules\...`) with the same interface.

---

## 8. Mapping to layered architecture

| Layer | Package location | Core location |
|-------|------------------|---------------|
| Routing | `config/routes.php` | `PrimaryRouter`, `FallbackRouter` |
| Controller | `src/Http/Controllers/` | `src/Http/Controller/*`, `src/Controllers/` |
| Application / domain | `src/Services/`, `src/Application/` | `src/Services/` |
| Presentation | `templates/` | `templates/` |
| Data access | inside services via `QueryUtils` (or future DBAL) | same rules |
| Cross-cutting UI | event subscribers | core dispatches events only |

---

## 9. Strangler migration (existing mini-app modules)

```text
Phase 0  Extract domain services → constructor DI
Phase 1  Add PluginInterface + config/routes.php health canary
Phase 2  Sync enable file from ModuleManagerListener
Phase 3  Move UI/API actions to FC controllers; dual-publish URLs
Phase 4  Delete public/index.php router; assets-only public/
Phase 5  Optional: Composer package; leave custom_modules
```

Legacy path remains valid until Phase 4 for that package.

---

## 10. Reference spike (illustrative paths)

These paths exist in the working spike used to validate the RFC (names may change upstream):

| Area | Path |
|------|------|
| Contracts | `src/Plugin/*` |
| FC dispatch | `src/Http/PrimaryRouter.php` |
| FC entry | `public/index.php` (primary then fallback) |
| Container | `config/services.php` |
| Enable file example | `sites/default/plugins.enabled.php` |
| Author guide | `Documentation/contribution-packages.md` |
| This companion | `docs/architecture/contribution-packages-architecture.md` |
| Isolated tests | `tests/Tests/Isolated/Plugin/*`, `tests/Tests/Isolated/Http/*` |
| Reference package | `interface/modules/custom_modules/oe-module-derm-ai/` |

Reference package demonstrates: `DermAiPlugin`, `config/routes.php`, health canary, enable-file sync on enable/disable, legacy `public/index.php` retained for strangler UI.

---

## 11. Open structural decisions (for maintainers)

1. Final namespace: `OpenEMR\Plugin` vs `OpenEMR\Module\Contribution` vs external interfaces package.  
2. Final URL prefix and whether UI and API share it.  
3. Whether package `services.php` is compiled into Firehed AutoDetect in v1 or deferred.  
4. Whether enable file is per-site only or also global install-level.  
5. How Composer install generates enable entries without Module Manager.  
6. Relationship of this primary router to REST/FHIR route finders (merge vs parallel).  

None of these block agreeing on the **directory roles** and **integration points A–J** above.

---

## 12. Reviewer checklist

- [ ] Core contracts live under `src/` (or agreed interfaces package), not under each module’s copy-pasted router.  
- [ ] FC order is primary match → fallback (integration A).  
- [ ] Bootstrap stays DB-free (integration B + D).  
- [ ] Package layout separates `config/routes.php`, DI services, event bootstrap, and static assets.  
- [ ] No requirement that new HTTP live under `custom_modules/.../public/index.php`.  
- [ ] Tests cover registry/router without database.  
- [ ] Auth fail-closed until session/OAuth middleware is real.  
- [ ] Core still does not `use` package business classes for optional features (events only).

---

## 13. One-paragraph summary for the RFC

> Contribution packages live as Composer- or Module-Manager-installable trees with `config/routes.php`, optional `config/services.php`, an entry class implementing a small core interface, event-only bootstrap, and SQL lifecycle. Core owns discovery (`sites/{tenant}/plugins.enabled.php`), registration (`PluginRegistry`), and dispatch (`PrimaryRouter` in `public/index.php` before `FallbackRouter`). That is the directory structure and the integration surface; product modules become consumers of those seams rather than private front controllers.
