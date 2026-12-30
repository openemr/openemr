# OpenEMR front-controller plugins

**Author quickstart.** For the maintainer-facing map of directories and core hooks, see **[contribution-packages-structure.md](contribution-packages-structure.md)** (RFC companion).

Plugins are **contribution packages**: services, declarative routes, event subscribers, and SQL lifecycle. They are **not** mini-applications with a private HTTP kernel.

## Request flow

```text
Client
  → public/index.php
      → bootstrap.php (PSR-11 container; no DB)
      → PrimaryRouter (core canaries + enabled plugin routes)
          → PluginAuthMiddleware
          → DI / zero-arg controller → PSR-7 Response
      → else FallbackRouter → legacy PHP scripts
```

## Stable URL prefix

Use **`/_oe/{plugin-id}/...`** for modern UI and machine endpoints.

Do **not** publish `/interface/modules/custom_modules/.../public/index.php` as the long-term API contract for mobile clients.

## Package layout

```text
oe-module-example/
  plugin.json                 # id, class, psr-4 autoload
  openemr.bootstrap.php       # thin: events only (transition)
  ModuleManagerListener.php   # install/enable + plugins.enabled.php sync
  config/
    routes.php                # list of route arrays
    services.php              # Firehed-style definitions (optional)
  src/
    ExamplePlugin.php         # implements PluginInterface
    Http/Controllers/
    Services/
  public/assets/              # static only long-term
```

## `plugin.json`

```json
{
  "id": "example",
  "class": "OpenEMR\\Modules\\Example\\ExamplePlugin",
  "autoload": {
    "psr-4": {
      "OpenEMR\\Modules\\Example\\": "src/"
    }
  }
}
```

## `config/routes.php`

```php
return [
    [
        'name' => 'example_health',
        'path' => '/_oe/example/health',
        'methods' => ['GET'],
        'controller' => HealthController::class,
        'auth' => 'none',   // session | oauth | none
        'csrf' => false,
        // 'acl' => 'admin:users',
    ],
];
```

## Enable file (per tenant)

Path: `{OE_SITE_DIR}/plugins.enabled.php`

Written when a Module Manager listener enables the module. Bootstrap stays DB-free.

```php
return [
    [
        'id' => 'example',
        'class' => \OpenEMR\Modules\Example\ExamplePlugin::class,
        // Install-relative path (preferred; works on host and in containers):
        'path' => 'interface/modules/custom_modules/oe-module-example',
    ],
];
```

## Auth modes (`PluginAuth`)

| Mode | Meaning | MVP behavior |
|------|---------|--------------|
| `none` | Explicit public canary | Allowed |
| `session` | Staff cookie session | **401** until middleware completes |
| `oauth` | API / phone clients | **401** until middleware completes |

Prefer existing `/apis` OAuth flows for production machine traffic until primary-router OAuth is finished.

## Core classes

| Class | Role |
|-------|------|
| `OpenEMR\Plugin\PluginInterface` | Plugin contract |
| `OpenEMR\Plugin\RouteDefinition` | Route value object |
| `OpenEMR\Plugin\EnabledPluginsFile` | Read/write enable list |
| `OpenEMR\Plugin\PluginRegistry` | Load plugins + Symfony routes |
| `OpenEMR\Http\PrimaryRouter` | Match + dispatch |
| `OpenEMR\Http\Middleware\PluginAuthMiddleware` | Auth gate |
| `OpenEMR\Http\Controller\CoreHealthController` | `GET /_oe/_core/health` |

## Reference implementation

`interface/modules/custom_modules/oe-module-derm-ai/` — ships `DermAiPlugin`, `config/routes.php`, health canary at `GET /_oe/derm-ai/health`, and Module Manager sync of `plugins.enabled.php`. Legacy `public/index.php` remains for config/recommendation UI during the strangler.

## Rules of thumb

1. Domain services: constructor DI only; no `$GLOBALS` for dependencies.
2. Controllers return responses; no `echo` of domain output.
3. Routes are data (name, method, path, controller); no webroot-baked path keys.
4. One temporary HTTP shell max, designed to be deleted.
5. Core never `use`s plugin classes for business logic — events only for core→plugin.
