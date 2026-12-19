<?php

declare(strict_types=1);

namespace System\Plugins;

use System\Core\Container;
use System\Database\Database;
use System\Database\Migrations\Migrator;

/**
 * Discovers, validates, installs, enables and loads plugins.
 *
 * Responsibilities
 *  - discover()   read plugins/<slug>/plugin.php and validate each manifest
 *  - activate()   load the enabled + installed plugins in dependency order,
 *                 register their autoloaders, and collect their contributions
 *  - contribute   routeFiles(), diFiles(), hookFiles(), viewNamespaces(),
 *                 langDirs(), migrationPaths() for Application to wire in
 *  - lifecycle    install(), enable(), disable(), upgrade(), uninstall()
 *
 * A broken plugin is recorded in errors() and skipped. activate() never throws
 * because of one plugin, so the application always boots.
 *
 * @see docs/features/plugins.md
 */
final class PluginManager
{
    /**
     * Framework version used to evaluate `requires.yantra` in manifests.
     * Keep in sync with composer.json "version" on every release.
     */
    public const FRAMEWORK_VERSION = '0.1.1';

    /** @var array<string,PluginManifest|null> slug => manifest (null = invalid) */
    private array $discovered = [];

    /** @var array<string,string> slug => reason it is not loaded */
    private array $errors = [];

    /** @var list<PluginManifest> */
    private array $active = [];

    /** @var array<string,true> namespaces already registered with the autoloader */
    private static array $autoloaded = [];

    private bool $activated = false;

    private int $lockDepth = 0;

    /** Receives human-readable progress lines from lifecycle methods (e.g. the CLI). */
    private $notifier = null;

    /** @var callable */
    private $logger;

    /**
     * @param list<string> $cacheDirs  route-cache directories to clear whenever the enabled set changes
     */
    public function __construct(
        private string $pluginsDir,
        private PluginStateStore $store,
        private array $cacheDirs = [],
        private ?string $lockFile = null,
        private ?Database $db = null,
        ?callable $logger = null,
    ) {
        $this->logger = $logger ?? static function (string $m): void {
            error_log('[yantra-plugins] ' . $m);
        };
    }

    /**
     * Standard layout for an application rooted at $basePath:
     *   plugins/                       plugin packages
     *   config/plugins.php             install + enable state
     *   storage/cache/routes/<scope>/  route caches (cleared on change)
     *   storage/cache/plugins.lock     lock for lifecycle commands
     */
    public static function forBasePath(string $basePath, ?Database $db = null, ?callable $logger = null): self
    {
        $base = rtrim($basePath, '/\\');
        return new self(
            pluginsDir: $base . '/plugins',
            store: new FilePluginStateStore($base . '/config/plugins.php'),
            cacheDirs: [
                $base . '/storage/cache/routes/web',
                $base . '/storage/cache/routes/api',
                $base . '/storage/cache/routes/admin',
            ],
            lockFile: $base . '/storage/cache/plugins.lock',
            db: $db,
            logger: $logger,
        );
    }

    // ------------------------------------------------------------------
    // Discovery and inspection
    // ------------------------------------------------------------------

    /**
     * Read every plugins/<slug>/plugin.php. Invalid manifests are recorded in
     * errors() instead of throwing.
     *
     * @return array<string,PluginManifest> valid manifests keyed by slug
     */
    public function discover(): array
    {
        $this->discovered = [];
        $this->errors = [];
        if (!is_dir($this->pluginsDir)) {
            return [];
        }

        foreach (glob($this->pluginsDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $file = $dir . '/plugin.php';
            $slug = basename($dir);
            if (!is_file($file)) {
                continue;
            }
            try {
                $data = require $file;
                if (!is_array($data)) {
                    throw new PluginException('plugin.php must return an array.');
                }
                $this->discovered[$slug] = PluginManifest::fromArray($data, $dir);
            } catch (\Throwable $e) {
                $this->discovered[$slug] = null;
                $this->errors[$slug] = $e->getMessage();
            }
        }

        return array_filter($this->discovered);
    }

    /** @return array<string,string> slug => error message */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @throws PluginException if the plugin is missing or its manifest is invalid. */
    public function manifest(string $slug): PluginManifest
    {
        // Always re-read: a long-lived manager must see a manifest that was
        // edited on disk (for example a new version before plugin:upgrade).
        $this->discover();
        $m = $this->discovered[$slug] ?? null;
        if ($m === null) {
            $reason = $this->errors[$slug] ?? 'plugin folder or plugin.php not found';
            throw new PluginException("Plugin '{$slug}' cannot be used: {$reason}");
        }
        return $m;
    }

    /** @return array<string,string> slug => installed version */
    public function installed(): array
    {
        return $this->store->load()['installed'];
    }

    /** @return list<string> enabled slugs, as stored (not dependency-checked) */
    public function enabled(): array
    {
        return $this->store->load()['enabled'];
    }

    public function isInstalled(string $slug): bool
    {
        return array_key_exists($slug, $this->installed());
    }

    public function isEnabled(string $slug): bool
    {
        return in_array($slug, $this->enabled(), true);
    }

    // ------------------------------------------------------------------
    // Activation (every request / every CLI run)
    // ------------------------------------------------------------------

    /**
     * Load the enabled plugins. Safe to call more than once; later calls
     * return the cached result.
     *
     * @return list<PluginManifest> active plugins in load order
     */
    public function activate(): array
    {
        if ($this->activated) {
            return $this->active;
        }

        $state     = $this->store->load();
        $installed = $state['installed'];
        $this->discover();

        // 1. Candidates: enabled, installed, and with a valid manifest.
        $candidates = [];
        foreach ($state['enabled'] as $slug) {
            if (!isset($installed[$slug])) {
                $this->errors[$slug] = 'enabled but not installed';
                continue;
            }
            $m = $this->discovered[$slug] ?? null;
            if ($m === null) {
                $this->errors[$slug] = $this->errors[$slug] ?? 'manifest missing or invalid';
                continue;
            }
            $candidates[$slug] = $m;
        }

        // 2. Drop plugins whose requirements fail, repeating until stable
        //    (a plugin is dropped if a plugin it needs was dropped).
        do {
            $changed = false;
            foreach ($candidates as $slug => $m) {
                $reason = $this->unmetReason($m, $candidates);
                if ($reason !== null) {
                    $this->errors[$slug] = $reason;
                    unset($candidates[$slug]);
                    $changed = true;
                }
            }
        } while ($changed);

        // 3. Order by dependencies (deterministic: ties broken by slug).
        ksort($candidates);
        $ordered = [];
        $visiting = [];
        foreach (array_keys($candidates) as $slug) {
            try {
                $this->visit($slug, $candidates, $ordered, $visiting);
            } catch (PluginException $e) {
                $this->errors[$slug] = $e->getMessage();
            }
        }

        // 4. Refuse duplicate view namespaces (first one in load order wins).
        $usedNs = [];
        $result = [];
        foreach ($ordered as $slug) {
            $m = $candidates[$slug];
            $clash = array_intersect(array_keys($m->views), array_keys($usedNs));
            if ($clash !== []) {
                $this->errors[$slug] = 'view namespace already used: ' . implode(', ', $clash);
                continue;
            }
            foreach (array_keys($m->views) as $ns) {
                $usedNs[$ns] = $slug;
            }
            $this->registerAutoloader($m);
            $result[] = $m;
        }

        foreach ($this->errors as $slug => $message) {
            ($this->logger)("plugin '{$slug}' not loaded: {$message}");
        }

        $this->activated = true;
        return $this->active = $result;
    }

    /** Set a callback that receives progress messages from lifecycle methods. */
    public function setNotifier(?callable $notifier): void
    {
        $this->notifier = $notifier;
    }

    /** @return list<PluginManifest> */
    public function active(): array
    {
        return $this->activate();
    }

    /** @return list<string> route files for one scope, in load order */
    public function routeFiles(string $scope): array
    {
        $files = [];
        foreach ($this->activate() as $m) {
            if (isset($m->routes[$scope])) {
                $files[] = $m->routes[$scope];
            }
        }
        return $files;
    }

    /** @return list<string> DI definition files, in load order */
    public function diFiles(): array
    {
        $out = [];
        foreach ($this->activate() as $m) {
            if ($m->di !== null) {
                $out[] = $m->di;
            }
        }
        return $out;
    }

    /** @return list<string> hook registration files, in load order */
    public function hookFiles(): array
    {
        $out = [];
        foreach ($this->activate() as $m) {
            if ($m->hooks !== null) {
                $out[] = $m->hooks;
            }
        }
        return $out;
    }

    /** @return array<string,string> namespace => directory */
    public function viewNamespaces(): array
    {
        $out = [];
        foreach ($this->activate() as $m) {
            foreach ($m->views as $ns => $dir) {
                $out[$ns] = $dir;
            }
        }
        return $out;
    }

    /** @return list<string> language folders (each holds en.json / mr.json) */
    public function langDirs(): array
    {
        $out = [];
        foreach ($this->activate() as $m) {
            if ($m->lang !== null) {
                $out[] = $m->lang;
            }
        }
        return $out;
    }

    /** @return list<string> migration folders */
    public function migrationPaths(): array
    {
        $out = [];
        foreach ($this->activate() as $m) {
            if ($m->migrations !== null) {
                $out[] = $m->migrations;
            }
        }
        return $out;
    }

    /**
     * Register plugin service definitions with the container. Core bindings
     * always win: a plugin cannot replace a key the application already defines.
     */
    public function registerDi(object $container): void
    {
        // Needs Container::definitionKeys() and addDefinitions(); any other container is left alone.
        if (!$container instanceof Container) {
            return;
        }
        $defined = array_flip($container->definitionKeys());
        foreach ($this->diFiles() as $file) {
            $defs = require $file;
            if (!is_array($defs)) {
                ($this->logger)("DI file did not return an array: {$file}");
                continue;
            }
            $add = [];
            foreach ($defs as $key => $factory) {
                if (isset($defined[$key])) {
                    ($this->logger)("DI key '{$key}' from {$file} ignored: already bound by core or another plugin");
                    continue;
                }
                $defined[$key] = true;
                $add[$key] = $factory;
            }
            if ($add !== []) {
                $container->addDefinitions($add);
            }
        }
    }

    /**
     * Run the hook registration files (they call add_action / add_filter).
     * Call once per request, before the router runs.
     */
    public function bootHooks(): void
    {
        foreach ($this->hookFiles() as $file) {
            try {
                require_once $file;
            } catch (\Throwable $e) {
                ($this->logger)("hooks file {$file} failed: " . $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------
    // Lifecycle
    // ------------------------------------------------------------------

    /**
     * Install: run migrations, run the install handler, record the version.
     * Does not enable the plugin.
     */
    public function install(string $slug): void
    {
        $this->withLock(function () use ($slug): void {
            $m     = $this->manifest($slug);
            $state = $this->store->load();

            if (isset($state['installed'][$slug])) {
                $this->say("'{$slug}' is already installed ({$state['installed'][$slug]}).");
                return;
            }

            $this->registerAutoloader($m);
            $this->runMigrations($m);
            $this->runHandler($m, 'install', $this->context($m));

            $state['installed'][$slug] = $m->version;
            $this->save($state);
            $this->say("installed '{$slug}' {$m->version}. Enable it with plugin:enable.");
        });
    }

    /**
     * Enable: check dependencies and conflicts, run the enable handler, add to
     * the enabled list, and clear route caches.
     */
    public function enable(string $slug): void
    {
        $this->withLock(function () use ($slug): void {
            $m     = $this->manifest($slug);
            $state = $this->store->load();

            if (!isset($state['installed'][$slug])) {
                throw new PluginException("'{$slug}' is not installed. Run plugin:install first.");
            }
            if (in_array($slug, $state['enabled'], true)) {
                $this->say("'{$slug}' is already enabled.");
                return;
            }

            $this->assertEnableable($m, $state);
            $this->registerAutoloader($m);
            $this->runHandler($m, 'enable', $this->context($m));

            $state['enabled'][] = $slug;
            $this->save($state);
            $this->clearRouteCache();
            $this->say("enabled '{$slug}'.");
        });
    }

    /**
     * Disable: refuse if an enabled plugin depends on this one, run the
     * disable handler, remove from the enabled list. Data is kept.
     */
    public function disable(string $slug): void
    {
        $this->withLock(function () use ($slug): void {
            $state = $this->store->load();
            if (!in_array($slug, $state['enabled'], true)) {
                $this->say("'{$slug}' is not enabled.");
                return;
            }

            $dependents = [];
            foreach ($state['enabled'] as $other) {
                if ($other === $slug) {
                    continue;
                }
                $om = $this->discovered[$other] ?? $this->tryManifest($other);
                if ($om !== null && in_array($slug, $om->requiresPlugins, true)) {
                    $dependents[] = $other;
                }
            }
            if ($dependents !== []) {
                throw new PluginException(
                    "Cannot disable '{$slug}': enabled plugins depend on it: " . implode(', ', $dependents)
                );
            }

            $m = $this->manifest($slug);
            $this->registerAutoloader($m);
            $this->runHandler($m, 'disable', $this->context($m));

            $state['enabled'] = array_values(array_diff($state['enabled'], [$slug]));
            $this->save($state);
            $this->clearRouteCache();
            $this->say("disabled '{$slug}'. Its data was kept.");
        });
    }

    /**
     * Upgrade to the version in the plugin folder. Downgrades are refused.
     */
    public function upgrade(string $slug): void
    {
        $this->withLock(function () use ($slug): void {
            $m     = $this->manifest($slug);
            $state = $this->store->load();

            if (!isset($state['installed'][$slug])) {
                throw new PluginException("'{$slug}' is not installed. Run plugin:install first.");
            }
            $from = $state['installed'][$slug];
            $to   = $m->version;

            $cmp = version_compare($to, $from);
            if ($cmp === 0) {
                $this->say("'{$slug}' is already at {$from}.");
                return;
            }
            if ($cmp < 0) {
                throw new PluginException("Downgrade of '{$slug}' from {$from} to {$to} is not supported.");
            }

            $this->registerAutoloader($m);
            $this->runMigrations($m);
            $this->runHandler($m, 'upgrade', $this->context($m, false, $from, $to));

            $state['installed'][$slug] = $to;
            $this->save($state);
            if (in_array($slug, $state['enabled'], true)) {
                $this->clearRouteCache();
            }
            $this->say("upgraded '{$slug}' {$from} -> {$to}.");
        });
    }

    /**
     * Uninstall: disable if enabled, run the uninstall handler, then forget the
     * plugin. Without $purge the handler keeps the plugin's data; with $purge
     * the handler is told to drop it (purge is the handler's job, not the framework's).
     */
    public function uninstall(string $slug, bool $purge = false): void
    {
        $this->withLock(function () use ($slug, $purge): void {
            $state = $this->store->load();
            if (!isset($state['installed'][$slug])) {
                throw new PluginException("'{$slug}' is not installed.");
            }

            if (in_array($slug, $state['enabled'], true)) {
                $this->disable($slug); // re-enters the lock safely below
                $state = $this->store->load();
            }

            $m = $this->manifest($slug);
            $this->registerAutoloader($m);
            $this->runHandler($m, 'uninstall', $this->context($m, $purge));

            unset($state['installed'][$slug]);
            $state['enabled'] = array_values(array_diff($state['enabled'], [$slug]));
            $this->save($state);
            $this->say($purge
                ? "uninstalled '{$slug}' and purged its data."
                : "uninstalled '{$slug}'. Its data was kept; reinstall to reuse it.");
        });
    }

    /**
     * Validate without changing state. Returns slug => list of problems.
     *
     * @return array<string,list<string>>
     */
    public function validate(): array
    {
        $this->discover();
        $report = [];
        foreach ($this->discovered as $slug => $m) {
            $problems = [];
            if ($m === null) {
                $problems[] = $this->errors[$slug] ?? 'invalid manifest';
            } else {
                $problems = array_merge($problems, $this->versionProblems($m));
            }
            $report[$slug] = $problems;
        }
        return $report;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Why a candidate cannot load given the other candidates, or null if it can.
     *
     * @param array<string,PluginManifest> $candidates
     */
    private function unmetReason(PluginManifest $m, array $candidates): ?string
    {
        $problems = $this->versionProblems($m);
        if ($problems !== []) {
            return implode('; ', $problems);
        }
        foreach ($m->requiresPlugins as $dep) {
            if (!isset($candidates[$dep])) {
                return "requires plugin '{$dep}', which is not enabled or not loadable";
            }
        }
        foreach ($m->conflicts as $other) {
            if (isset($candidates[$other])) {
                return "conflicts with enabled plugin '{$other}'";
            }
        }
        foreach ($candidates as $other => $om) {
            if ($other !== $m->slug && in_array($m->slug, $om->conflicts, true)) {
                return "conflicts with enabled plugin '{$other}'";
            }
        }
        return null;
    }

    /** @return list<string> */
    private function versionProblems(PluginManifest $m): array
    {
        $problems = [];
        if (!self::satisfies(PHP_VERSION, $m->requiresPhp)) {
            $problems[] = "needs PHP {$m->requiresPhp} (running " . PHP_VERSION . ')';
        }
        if (!self::satisfies(self::FRAMEWORK_VERSION, $m->requiresYantra)) {
            $problems[] = "needs Yantra {$m->requiresYantra} (running " . self::FRAMEWORK_VERSION . ')';
        }
        return $problems;
    }

    /**
     * Compare a version with a constraint such as ">=8.1", "<2.0", "=1.2.3" or "*".
     */
    public static function satisfies(string $version, string $constraint): bool
    {
        $c = trim($constraint);
        if ($c === '' || $c === '*') {
            return true;
        }
        if (!preg_match('/^(>=|<=|>|<|=)?\s*(\S+)$/', $c, $mm)) {
            return false;
        }
        $op = $mm[1] === '' || $mm[1] === '=' ? '==' : $mm[1];
        return version_compare($version, $mm[2], $op);
    }

    /**
     * Depth-first visit that emits dependencies before dependents.
     *
     * @param array<string,PluginManifest> $candidates
     * @param list<string>                 $ordered
     * @param array<string,true>           $visiting
     */
    private function visit(string $slug, array $candidates, array &$ordered, array &$visiting): void
    {
        if (in_array($slug, $ordered, true)) {
            return;
        }
        if (isset($visiting[$slug])) {
            throw new PluginException("dependency cycle involving '{$slug}'");
        }
        $visiting[$slug] = true;
        foreach ($candidates[$slug]->requiresPlugins as $dep) {
            $this->visit($dep, $candidates, $ordered, $visiting);
        }
        unset($visiting[$slug]);
        $ordered[] = $slug;
    }

    /** @param array{installed: array<string,string>, enabled: list<string>} $state */
    private function assertEnableable(PluginManifest $m, array $state): void
    {
        $problems = $this->versionProblems($m);
        if ($problems !== []) {
            throw new PluginException("'{$m->slug}' " . implode('; ', $problems));
        }
        foreach ($m->requiresPlugins as $dep) {
            if (!in_array($dep, $state['enabled'], true)) {
                throw new PluginException("'{$m->slug}' requires '{$dep}', which must be enabled first.");
            }
        }
        foreach ($m->conflicts as $other) {
            if (in_array($other, $state['enabled'], true)) {
                throw new PluginException("'{$m->slug}' conflicts with enabled plugin '{$other}'.");
            }
        }
        foreach ($state['enabled'] as $other) {
            $om = $this->tryManifest($other);
            if ($om !== null && in_array($m->slug, $om->conflicts, true)) {
                throw new PluginException("'{$m->slug}' conflicts with enabled plugin '{$other}'.");
            }
        }
    }

    private function tryManifest(string $slug): ?PluginManifest
    {
        try {
            return $this->manifest($slug);
        } catch (PluginException) {
            return null;
        }
    }

    private function context(PluginManifest $m, bool $purge = false, ?string $from = null, ?string $to = null): PluginContext
    {
        return new PluginContext($m, $this->db, $purge, $from, $to, $this->logger);
    }

    private function runHandler(PluginManifest $m, string $event, PluginContext $ctx): void
    {
        $class = $m->lifecycle[$event] ?? null;
        if ($class === null) {
            return;
        }
        if (!class_exists($class)) {
            throw new PluginException("Lifecycle handler {$class} for '{$event}' does not exist.");
        }
        $handler = new $class();
        if (!is_callable($handler)) {
            throw new PluginException("Lifecycle handler {$class} must be invokable (__invoke).");
        }
        $handler($ctx);
    }

    private function runMigrations(PluginManifest $m): void
    {
        if ($m->migrations === null) {
            return;
        }
        if ($this->db === null) {
            throw new PluginException("Plugin '{$m->slug}' has migrations but no database is configured.");
        }
        $migrator = new Migrator($this->db, [$m->migrations]);
        $migrator->migrate();
    }

    private function registerAutoloader(PluginManifest $m): void
    {
        // Keyed by namespace AND folder, so a plugin re-installed from a
        // different path (or a test fixture) gets its own autoloader.
        $prefix = $m->namespace;
        $src    = $m->srcDir();
        $key    = $prefix . '|' . $src;
        if (isset(self::$autoloaded[$key])) {
            return;
        }
        self::$autoloaded[$key] = true;
        spl_autoload_register(static function (string $class) use ($prefix, $src): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $file = $src . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }

    private function clearRouteCache(): void
    {
        foreach ($this->cacheDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    /** Persist state and forget the in-memory activation so the next call sees the change. */
    private function save(array $state): void
    {
        $this->store->save($state);
        $this->activated = false;
        $this->active = [];
    }

    /**
     * Run $fn under an exclusive file lock. Re-entrant within one process, so a
     * lifecycle method may call another (uninstall -> disable) without deadlocking.
     */
    private function withLock(callable $fn): void
    {
        if ($this->lockFile === null || $this->lockDepth > 0) {
            $this->lockDepth++;
            try {
                $fn();
            } finally {
                $this->lockDepth--;
            }
            return;
        }
        $dir = dirname($this->lockFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $fp = fopen($this->lockFile, 'c');
        if ($fp === false) {
            throw new PluginException("Cannot open lock file {$this->lockFile}");
        }
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            throw new PluginException("Cannot lock {$this->lockFile}");
        }
        $this->lockDepth++;
        try {
            $fn();
        } finally {
            $this->lockDepth--;
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function say(string $message): void
    {
        if ($this->notifier !== null) {
            ($this->notifier)($message);
        }
    }
}
