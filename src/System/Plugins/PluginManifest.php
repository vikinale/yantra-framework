<?php

declare(strict_types=1);

namespace System\Plugins;

/**
 * Parsed, validated plugin manifest (plugins/<slug>/plugin.php).
 *
 * The framework validates only the structural contract. Anything application
 * specific (RBAC permissions, navigation items, settings screens, ...) goes
 * under the free-form `extra` key and is read by the application itself.
 *
 * @see docs/features/plugins.md
 */
final class PluginManifest
{
    public const SCOPES = ['web', 'api', 'admin'];

    /** @var list<string> */
    public const LIFECYCLE_KEYS = ['install', 'enable', 'disable', 'upgrade', 'uninstall'];

    /**
     * @param array<string,string>  $routes      scope => absolute route file path
     * @param array<string,string>  $views       namespace => absolute directory
     * @param array<string,string>  $lifecycle   event => handler class name
     * @param list<string>          $requiresPlugins
     * @param list<string>          $conflicts
     * @param array<string,mixed>   $extra
     */
    private function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly string $version,
        public readonly string $description,
        public readonly string $dir,
        public readonly string $namespace,
        public readonly string $requiresYantra,
        public readonly string $requiresPhp,
        public readonly array $requiresPlugins,
        public readonly array $conflicts,
        public readonly array $routes,
        public readonly ?string $di,
        public readonly ?string $hooks,
        public readonly ?string $lang,
        public readonly array $views,
        public readonly ?string $migrations,
        public readonly array $lifecycle,
        public readonly array $extra,
    ) {
    }

    /**
     * Build and validate a manifest from the array returned by plugin.php.
     *
     * @param array<string,mixed> $data
     * @throws PluginException on any structural problem.
     */
    public static function fromArray(array $data, string $dir): self
    {
        $dir  = rtrim(str_replace('\\', '/', $dir), '/');
        $slug = self::str($data, 'slug', true);
        $folder = basename($dir);

        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $slug)) {
            throw new PluginException("Invalid slug '{$slug}': use lowercase letters, digits and dashes (2-40 chars).");
        }
        if ($slug !== $folder) {
            throw new PluginException("Slug '{$slug}' does not match folder name '{$folder}'.");
        }

        $version = self::str($data, 'version', true);
        if (!self::isSemver($version)) {
            throw new PluginException("Version '{$version}' is not semver (MAJOR.MINOR.PATCH).");
        }

        $namespace = self::str($data, 'namespace', true);
        if (!str_ends_with($namespace, '\\')) {
            throw new PluginException("Namespace '{$namespace}' must end with a backslash.");
        }

        $requires = is_array($data['requires'] ?? null) ? $data['requires'] : [];
        $requiresYantra = (string)($requires['yantra'] ?? '*');
        $requiresPhp    = (string)($requires['php'] ?? '*');
        $requiresPlugins = self::strList($requires['plugins'] ?? [], 'requires.plugins');
        $conflicts       = self::strList($data['conflicts'] ?? [], 'conflicts');

        // Route files: scope => relative path.
        $routes = [];
        foreach ((array)($data['routes'] ?? []) as $scope => $rel) {
            if (!in_array($scope, self::SCOPES, true)) {
                throw new PluginException("Unknown route scope '{$scope}' (allowed: web, api, admin).");
            }
            $routes[$scope] = self::inside($dir, (string)$rel, "routes.{$scope}", true);
        }

        $di         = isset($data['di'])         ? self::inside($dir, (string)$data['di'], 'di', true) : null;
        $hooks      = isset($data['hooks'])      ? self::inside($dir, (string)$data['hooks'], 'hooks', true) : null;
        $lang       = isset($data['lang'])       ? self::inside($dir, (string)$data['lang'], 'lang', false) : null;
        $migrations = isset($data['migrations']) ? self::inside($dir, (string)$data['migrations'], 'migrations', false) : null;

        $views = [];
        foreach ((array)($data['views'] ?? []) as $ns => $rel) {
            if (!is_string($ns) || !preg_match('/^[a-z][a-z0-9-]*$/', $ns)) {
                throw new PluginException("Invalid view namespace '{$ns}'.");
            }
            $views[$ns] = self::inside($dir, (string)$rel, "views.{$ns}", false);
        }

        $lifecycle = [];
        foreach (self::LIFECYCLE_KEYS as $key) {
            if (isset($data[$key])) {
                $class = (string)$data[$key];
                if (!str_starts_with($class, $namespace)) {
                    // Handler classes must live in the plugin's own namespace.
                    throw new PluginException("Lifecycle handler for '{$key}' must be in namespace {$namespace}.");
                }
                $lifecycle[$key] = $class;
            }
        }

        $extra = is_array($data['extra'] ?? null) ? $data['extra'] : [];

        return new self(
            slug: $slug,
            name: self::str($data, 'name', false) ?? $slug,
            version: $version,
            description: (string)($data['description'] ?? ''),
            dir: $dir,
            namespace: $namespace,
            requiresYantra: $requiresYantra,
            requiresPhp: $requiresPhp,
            requiresPlugins: $requiresPlugins,
            conflicts: $conflicts,
            routes: $routes,
            di: $di,
            hooks: $hooks,
            lang: $lang,
            views: $views,
            migrations: $migrations,
            lifecycle: $lifecycle,
            extra: $extra,
        );
    }

    /** Absolute path of the PSR-4 source root (namespace => src/). */
    public function srcDir(): string
    {
        return $this->dir . '/src';
    }

    /** @return array<string,mixed> */
    public function extra(): array
    {
        return $this->extra;
    }

    // ---- helpers -----------------------------------------------------------

    /** @param array<string,mixed> $data */
    private static function str(array $data, string $key, bool $required): ?string
    {
        if (!isset($data[$key]) || !is_string($data[$key]) || trim($data[$key]) === '') {
            if ($required) {
                throw new PluginException("Manifest field '{$key}' is required.");
            }
            return null;
        }
        return trim($data[$key]);
    }

    /** @return list<string> */
    private static function strList(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw new PluginException("Manifest field '{$field}' must be a list.");
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || !preg_match('/^[a-z0-9][a-z0-9-]{1,39}$/', $item)) {
                throw new PluginException("Manifest field '{$field}' contains an invalid slug.");
            }
            $out[] = $item;
        }
        return $out;
    }

    private static function isSemver(string $v): bool
    {
        return (bool)preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $v);
    }

    /**
     * Resolve a relative path inside the plugin folder and refuse anything
     * that escapes it (e.g. "../../App/Config").
     */
    private static function inside(string $dir, string $rel, string $field, bool $mustBeFile): string
    {
        if ($rel === '' || str_contains($rel, "\0") || preg_match('~^(/|[A-Za-z]:)~', $rel)) {
            throw new PluginException("Manifest path '{$field}' must be a relative path.");
        }
        $full = $dir . '/' . ltrim(str_replace('\\', '/', $rel), '/');
        $real = realpath($full);
        $base = realpath($dir);
        if ($real === false || $base === false) {
            throw new PluginException("Manifest path '{$field}' does not exist: {$rel}");
        }
        $real = str_replace('\\', '/', $real);
        $base = str_replace('\\', '/', $base);
        if (!str_starts_with($real . '/', $base . '/')) {
            throw new PluginException("Manifest path '{$field}' escapes the plugin folder.");
        }
        if ($mustBeFile && !is_file($real)) {
            throw new PluginException("Manifest path '{$field}' is not a file: {$rel}");
        }
        if (!$mustBeFile && !is_dir($real)) {
            throw new PluginException("Manifest path '{$field}' is not a directory: {$rel}");
        }
        return $real;
    }
}
