# Plugins

Plugins let a Yantra project add, remove and extend features without editing core code. A plugin is a folder with a manifest; the framework discovers it, validates it, loads it when it is enabled, and gives you lifecycle commands to install, enable, disable, upgrade and uninstall it.

The plugin system is **opt-in**. A project with no `plugins/` folder and no `config/plugins.php` behaves exactly as before: nothing is read, nothing is registered, and no route, binding, hook or view changes.

## Contents

1. [Concepts](#concepts)
2. [Folder layout](#folder-layout)
3. [Manifest reference](#manifest-reference)
4. [How a plugin is loaded](#how-a-plugin-is-loaded)
5. [Contribution points](#contribution-points)
6. [Lifecycle: install, enable, disable, upgrade, uninstall](#lifecycle)
7. [Commands](#commands)
8. [Lifecycle handlers](#lifecycle-handlers)
9. [State storage](#state-storage)
10. [Failure handling](#failure-handling)
11. [Rules for plugin authors](#rules-for-plugin-authors)
12. [Limitations](#limitations)
13. [API reference](#api-reference)

---

## Concepts

| Term | Meaning |
|---|---|
| **Plugin** | A folder `plugins/<slug>/` with a `plugin.php` manifest. |
| **Slug** | Lowercase id, `[a-z0-9-]`, 2–40 characters. Must equal the folder name. |
| **Installed** | Recorded in the state file. Migrations have run and the `install` handler has completed. |
| **Enabled** | Listed in the state file as enabled. Only enabled plugins contribute routes, bindings, hooks and views. |
| **Active** | Installed, enabled, valid, and loaded for this request. |

An installed plugin can be disabled. Disabling hides its contributions and keeps its data.

---

## Folder layout

```
plugins/
└── agent-app/
    ├── plugin.php          manifest (required)
    ├── src/                PSR-4 classes, namespace from the manifest
    │   └── Lifecycle/      lifecycle handler classes
    ├── routes/
    │   ├── web.php         route file for scope "web"
    │   ├── api.php         route file for scope "api"
    │   └── admin.php       route file for scope "admin"
    ├── config/
    │   └── di.php          service definitions (optional)
    ├── hooks.php           add_action / add_filter registrations (optional)
    ├── lang/               en.json, mr.json (optional, read by the application)
    ├── views/              view files, addressed as "<namespace>::name"
    └── migrations/         migration files (optional)
```

Everything except `plugin.php` is optional.

---

## Manifest reference

`plugins/<slug>/plugin.php` returns an array:

```php
<?php
declare(strict_types=1);

return [
    'slug'        => 'agent-app',              // required, must match folder name
    'name'        => 'Field Agent App',
    'version'     => '1.0.0',                  // required, semver
    'description' => 'Field-agent collection app.',
    'namespace'   => 'Plugins\\AgentApp\\',    // required, must end with "\"; maps to src/

    'requires' => [
        'yantra'  => '>=0.1.0',                // framework version constraint
        'php'     => '>=8.1',                  // PHP version constraint
        'plugins' => [],                       // slugs that must be enabled first
    ],
    'conflicts' => [],                         // slugs that must not be enabled together

    'routes' => [
        'web'   => 'routes/web.php',
        'api'   => 'routes/api.php',
        'admin' => 'routes/admin.php',
    ],
    'di'         => 'config/di.php',
    'hooks'      => 'hooks.php',
    'lang'       => 'lang',                    // directory
    'views'      => ['agent-app' => 'views'],  // namespace => directory
    'migrations' => 'migrations',              // directory

    // Lifecycle handlers (classes in the plugin namespace, invokable)
    'install'   => 'Plugins\\AgentApp\\Lifecycle\\Install',
    'enable'    => 'Plugins\\AgentApp\\Lifecycle\\Enable',
    'disable'   => 'Plugins\\AgentApp\\Lifecycle\\Disable',
    'upgrade'   => 'Plugins\\AgentApp\\Lifecycle\\Upgrade',
    'uninstall' => 'Plugins\\AgentApp\\Lifecycle\\Uninstall',

    // Free-form data for the application (permissions, navigation, settings).
    // The framework does not interpret it.
    'extra' => [
        'permissions' => [['agent.app.collect', 'agent', 'Collect deposits']],
    ],
];
```

### Field rules

| Field | Required | Rule |
|---|---|---|
| `slug` | yes | `^[a-z0-9][a-z0-9-]{1,39}$` and equal to the folder name. |
| `name` | no | Display name. Defaults to the slug. |
| `version` | yes | `MAJOR.MINOR.PATCH` with an optional pre-release suffix. |
| `namespace` | yes | Ends with `\`. Classes in it load from `src/`. |
| `requires.yantra` | no | Constraint against `PluginManager::FRAMEWORK_VERSION`. Default `*`. |
| `requires.php` | no | Constraint against `PHP_VERSION`. Default `*`. |
| `requires.plugins` | no | List of slugs, each a valid slug. |
| `conflicts` | no | List of slugs, each a valid slug. |
| `routes` | no | Keys must be `web`, `api` or `admin`. Each path must be an existing file. |
| `di`, `hooks` | no | Existing files. |
| `lang`, `migrations` | no | Existing directories. |
| `views` | no | Namespace matches `^[a-z][a-z0-9-]*$`; directory must exist. |
| lifecycle keys | no | Class name must start with `namespace`. |
| `extra` | no | Must be an array if present. |

**Path safety.** Every manifest path is resolved with `realpath()` and must stay inside the plugin folder. `../` and absolute paths are refused.

Constraints accept `*`, `1.2.3`, `=1.2.3`, `>=`, `>`, `<=`, `<`.

---

## How a plugin is loaded

`Application` does this automatically. You do not call anything for it to work.

1. **Constructor.** `Application::__construct()` creates a `PluginManager` for the base path and calls `registerDi()`. Plugin service definitions are added after the application's own definitions. A key that already exists is never overwritten.
2. **`initRoutes()`.** For each scope (`web`, `api`, `admin`), the active plugins' route files are appended **after** the application's files. Core routes keep their order, so literal paths still win over wildcards.
3. **`boot()`.** Plugin view namespaces are registered on the view renderer, and each plugin's `hooks.php` is required once, so its `add_action` / `add_filter` calls run before the router.

Activation happens on first use and is cached for the request. It is safe to call the accessors repeatedly.

```php
$app = Application::create($env);
$app->initRoutes([...]);   // plugin route files are added here
$app->boot();              // plugin views and hooks are registered here
```

Plugin routes appear only if the application calls `initRoutes()`. Any application that calls it already gets plugin routes with no code change.

### Activation order

- **Dependency order.** A plugin loads after every plugin in its `requires.plugins`. Ties are broken alphabetically by slug, so the order is deterministic.
- **Requirements are checked per plugin.** Missing dependencies, conflicts, version mismatches and dependency cycles disable only the affected plugins; the rest still load.
- **View namespaces are unique.** When two plugins claim the same namespace, the first in load order wins and the other is reported as an error.

---

## Contribution points

### Routes

Each route file returns a closure, the same shape as an application route file:

```php
<?php
return function (\System\Core\Routing\RouteCollector $r): void {
    $r->get('/agent-app/today', [\Plugins\AgentApp\Controllers\TodayController::class, 'index']);
};
```

Use your slug as the path prefix to avoid collisions with core routes.

### Services (DI)

`config/di.php` returns the same shape as `config/dependencies.php`:

```php
<?php
return [
    \Plugins\AgentApp\Services\Collector::class => function ($c) {
        return new \Plugins\AgentApp\Services\Collector($c->get(\System\Database\Database::class));
    },
];
```

Core bindings always win. A plugin key that is already bound is ignored, and a line is written to the log.

### Hooks

`hooks.php` registers listeners with the framework's hook functions:

```php
<?php
add_action('member.created', function ($member): void {
    // react to the event; never throw out of a listener
});
```

Plugins can also define their own events, using the prefix `plugin.<slug>.`, and fire them with `do_action()`.

### Views

Views in a plugin's `views` directory are addressed through their namespace:

```php
echo $app->view()->render('agent-app::today', $data);
```

### Language files

The framework does not load translation files. Read them from `$manager->langDirs()` in your application's translation loader. Keep keys prefixed by the slug (for example `agent_app.nav.today`) so they cannot overwrite core keys.

### Migrations

`$manager->migrationPaths()` lists plugin migration folders. Install and upgrade run the plugin's own folder through `Migrator`.

- Migration file names are global in the migration ledger, so prefix them with the slug, for example `0001_agent_app_schema.php`.
- Keep table names prefixed by the slug as well, for example `plg_agent_app_collections`.

### Application-specific data

`extra` in the manifest carries data the framework does not interpret. A product built on Yantra reads it, for example to add RBAC permission codes or navigation items. The framework does not decide what those mean.

---

## Lifecycle

```
            plugin:install               plugin:enable
  (none) ──────────────────▶ INSTALLED ─────────────────▶ ENABLED
                               ▲  │ ▲                       │
                               │  │ └────── plugin:disable ─┘
                plugin:upgrade │  └──── plugin:uninstall ──▶ (none)
                  (version up) │
                               └─ stays installed
```

| Operation | Effect |
|---|---|
| **install** | Runs migrations, then `install` handler, then records the version. Does not enable. Idempotent. |
| **enable** | Checks requirements, runs `enable` handler, adds to enabled list, clears route caches. Idempotent. |
| **disable** | Refuses if an enabled plugin depends on it. Runs `disable` handler, removes from enabled list, clears route caches. **Data is kept.** |
| **upgrade** | Runs new migrations, then `upgrade` handler with from/to versions, then records the new version. Downgrades are refused. |
| **uninstall** | Disables if enabled, runs `uninstall` handler, forgets the plugin. Without `--purge` the handler keeps data; with `--purge` it is told to drop it. |

The framework never drops plugin tables itself. Purging is the plugin's `uninstall` handler's job, using `$ctx->purge()`.

Operations hold an exclusive lock on `storage/cache/plugins.lock`, so two commands cannot change state at once.

---

## Commands

| Command | Purpose |
|---|---|
| `yantra plugin:list` | Every plugin with version, installed, enabled and status. |
| `yantra plugin:info <slug>` | Manifest details and current state. |
| `yantra plugin:validate` | Checks every manifest and compatibility. No state change. Safe in CI. Exits 1 on any failure. |
| `yantra plugin:install <slug>` | Install (see above). |
| `yantra plugin:enable <slug>` | Enable. |
| `yantra plugin:disable <slug>` | Disable. |
| `yantra plugin:upgrade <slug>` | Upgrade to the version in the folder. |
| `yantra plugin:uninstall <slug>` | Uninstall, keeping data. |
| `yantra plugin:uninstall <slug> --purge --force` | Uninstall and purge data. Irreversible. `--force` is required. |

Typical sequence after copying a plugin into `plugins/`:

```powershell
yantra plugin:validate
yantra plugin:install agent-app
yantra plugin:enable agent-app
yantra plugin:list
```

Commands that need a database use the application's connection. Without one, commands that do not run migrations still work.

---

## Lifecycle handlers

A handler is a class in the plugin namespace with an `__invoke` method:

```php
<?php
namespace Plugins\AgentApp\Lifecycle;

use System\Plugins\PluginContext;

final class Install
{
    public function __invoke(PluginContext $ctx): void
    {
        $ctx->db()->execute(
            "INSERT IGNORE INTO plg_agent_app_settings (k, v) VALUES ('batch', '50')"
        );
        $ctx->log('seeded settings');
    }
}
```

`PluginContext` provides:

| Method | Returns |
|---|---|
| `slug()`, `version()`, `dir()`, `manifest()` | Identity and location. |
| `db()` | The application's connection. Throws if there is none. |
| `purge()` | `true` only during `plugin:uninstall --purge`. |
| `fromVersion()`, `toVersion()` | Set during `upgrade`; `null` otherwise. |
| `log($message)` | Writes to the plugin logger. |

Write handlers to be **idempotent**. A failed install can be run again, and the handler will be called again.

---

## State storage

State is a PHP file, `config/plugins.php`:

```php
<?php
// Managed by the yantra plugin commands. Edit with care.
return [
    'installed' => ['agent-app' => '1.0.0'],
    'enabled'   => ['agent-app'],
];
```

- A missing file means nothing is installed or enabled.
- Writes are atomic: a temporary file is written and renamed over the target.
- Hand-editing is possible but not recommended. Clear the route cache after an edit.

To keep state in a database, implement `System\Plugins\PluginStateStore` and construct `PluginManager` with it.

---

## Failure handling

| Failure | Result |
|---|---|
| Manifest missing, unreadable or invalid | Plugin skipped; error recorded in `errors()`. |
| Required plugin missing or not loadable | Dependent plugin skipped. |
| Conflict with an enabled plugin | Later plugin skipped. |
| Dependency cycle | Plugins in the cycle skipped. |
| Duplicate view namespace | Later plugin skipped. |
| Lifecycle handler throws | Command reports the error. State is not changed by the failed step. |
| Hook file throws | Logged; other hooks and the request continue. |
| DI key already bound | Plugin's definition ignored; logged. |

**Activation never throws** because of a plugin. A broken plugin is logged and skipped, and the application still boots. Lifecycle commands do throw on failure, and the CLI prints the message and exits 1.

Errors are available from `$app->plugins()->errors()` and `yantra plugin:validate`.

---

## Rules for plugin authors

1. Keep everything under `plugins/<slug>/`. Do not write into the framework or application core.
2. Prefix route paths, CSRF scopes, permission codes, table names, migration names and translation keys with your slug.
3. Use full class names for middleware. The framework's middleware alias map is fixed.
4. Make lifecycle handlers idempotent.
5. Hook listeners must catch their own exceptions.
6. Do not drop data outside `$ctx->purge()`.
7. Declare every dependency in `requires.plugins` and every clash in `conflicts`.
8. Keep `en` and `mr` (or whatever locales you ship) with identical key sets.

---

## Limitations

- **Route collisions are not detected** by the framework. Two plugins, or a plugin and the application, can register the same path, and the router decides which one answers. Prefix paths to avoid this.
- **Lang files are not loaded** by the framework. The application must read `langDirs()`.
- **Migration numbering is global.** Use slug-prefixed file names.
- **Route cache location is fixed** at `storage/cache/routes/{web,api,admin}`. Enable and disable clear those folders.
- **Remote install is not supported.** Plugins are copied into `plugins/` by your deployment.
- **Plugins are trusted code** and run with the application's full privileges. Install only plugins you trust.

---

## API reference

### `System\Core\Application`

| Method | Description |
|---|---|
| `plugins(): PluginManager` | The plugin manager for this application. |

### `System\Plugins\PluginManager`

| Method | Description |
|---|---|
| `forBasePath(string $basePath, ?Database $db = null, ?callable $logger = null): self` | Standard layout for a project root. |
| `discover(): array` | Read and validate every `plugins/<slug>/plugin.php`. |
| `manifest(string $slug): PluginManifest` | One valid manifest, or throws `PluginException`. |
| `installed(): array`, `enabled(): array` | State. |
| `isInstalled(string $slug): bool`, `isEnabled(string $slug): bool` | State checks. |
| `activate(): array` | Load enabled plugins in dependency order. Cached. |
| `active(): array` | Same as `activate()`. |
| `routeFiles(string $scope): array` | Route files for a scope. |
| `diFiles(): array`, `hookFiles(): array` | Contribution files in load order. |
| `viewNamespaces(): array` | Namespace => directory. |
| `langDirs(): array`, `migrationPaths(): array` | Folders in load order. |
| `registerDi(Container $c): void` | Add plugin definitions without overriding core keys. |
| `bootHooks(): void` | Require each plugin's hooks file once. |
| `errors(): array` | Slug => reason, for every plugin not loaded. |
| `validate(): array` | Slug => list of problems, with no state change. |
| `install`, `enable`, `disable`, `upgrade`, `uninstall(string $slug, bool $purge = false)` | Lifecycle. Throw `PluginException` on failure. |
| `setNotifier(?callable $fn)` | Receive progress messages (used by the CLI). |
| `satisfies(string $version, string $constraint): bool` | Version constraint check. |
| `PluginManager::FRAMEWORK_VERSION` | Version used for `requires.yantra`. Keep in sync with `composer.json`. |

### `System\Plugins\PluginManifest`

Read-only properties: `slug`, `name`, `version`, `description`, `dir`, `namespace`, `requiresYantra`, `requiresPhp`, `requiresPlugins`, `conflicts`, `routes`, `di`, `hooks`, `lang`, `views`, `migrations`, `lifecycle`, `extra`. Methods: `srcDir()`, `extra()`.

### `System\Plugins\PluginContext`

See [Lifecycle handlers](#lifecycle-handlers).

### `System\Plugins\PluginStateStore` and `FilePluginStateStore`

`load(): array{installed, enabled}` and `save(array $state): void`. `FilePluginStateStore` writes `config/plugins.php` atomically.

### `System\Plugins\PluginException`

Thrown for every plugin problem. Its message is written for people.
