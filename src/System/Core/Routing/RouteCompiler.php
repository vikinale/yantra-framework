<?php
declare(strict_types=1);

namespace System\Core\Routing;

/**
 * RouteCompiler
 *  - Converts RouteCollector route definitions into per-method cache buckets:
 *      {cacheDir}/GET.php     => ['static'=>..., 'dynamic'=>...]
 *      {cacheDir}/POST.php    => ['static'=>..., 'dynamic'=>...]
 *      {cacheDir}/__index.php => ['p:<sha1(path)>' => ['GET'=>true,'POST'=>true]]
 *
 * Dynamic patterns supported:
 *  - /users/{id}
 *  - /users/{id:\d+}
 */
final class RouteCompiler
{
    /**
     * @param array<int, array<string,mixed>> $routes
     * @return array<string, mixed>  // keyed by METHOD + '__index'
     */
    public function compile(array $routes): array
    {
        /** @var array<string, array{static:array<string,array>, dynamic:array<int,array>}> $compiled */
        $compiled = [];

        /** @var array<string, array<string,bool>> $pathIndex */
        $pathIndex = [];

        /** @var array<string, array{path: string, method: string}> $namedRoutes */
        $namedRoutes = [];

        foreach ($routes as $r) {
            $this->assertRoute($r);

            $method = strtoupper(trim((string)$r['method']));
            $path   = (string)$r['path'];
            $name   = trim((string)($r['name'] ?? ''));

            $handler = $r['handler'];

            $middleware = $r['middleware'] ?? [];
            if (is_string($middleware)) {
                $middleware = [$middleware];
            }
            if (!is_array($middleware)) {
                $middleware = [];
            }
            $middleware = $this->normalizeMiddlewareList($middleware);

            if (!isset($compiled[$method])) {
                $compiled[$method] = ['static' => [], 'dynamic' => []];
            }

            // Dynamic?
            if (str_contains($path, '{')) {
                [$regex, $vars] = $this->toRegexWithVars($path);

                $compiled[$method]['dynamic'][] = [
                    'regex'      => $regex,
                    'vars'       => $vars,
                    'handler'    => $handler,
                    'middleware' => $middleware,
                    'pattern'    => $path, // debug/helpful for introspection
                    'name'       => $name,
                ];
            } else {
                $compiled[$method]['static'][$path] = [
                    'handler'    => $handler,
                    'middleware' => $middleware,
                    'name'       => $name,
                ];
            }

            // Register named route for URL generation
            if ($name !== '') {
                $namedRoutes[$name] = [
                    'path'   => $path,
                    'method' => $method,
                ];
            }

            // 405 index: based on exact pattern string (same key used by Router)
            $pathIndex['p:' . sha1($path)][$method] = true;
        }

        $compiled['__index'] = $pathIndex;
        $compiled['__names'] = $namedRoutes;
        return $compiled;
    }

    /**
     * Generate per-method cache files into directory:
     *  - routes/GET.php
     *  - routes/POST.php
     *  - routes/__index.php
     *
     * @param array<int, array<string,mixed>> $routes
     */
    public function compileToMethodCacheDir(array $routes, string $cacheDir, array $errors = []): void
    {
        $this->writeToMethodCacheDir($this->compile($routes), $cacheDir, $this->normalizeErrors($errors));
    }

    /**
     * Write buckets from compile() and errors from normalizeErrors() to the
     * cache directory. Method buckets go first and the index after them, so a
     * reader that finds __index.php also finds the method files.
     *
     * @param array<string, mixed> $compiled
     * @param array<int, array{handler:mixed, middleware:array}> $errors
     */
    public function writeToMethodCacheDir(array $compiled, string $cacheDir, array $errors = []): void
    {
        $this->ensureDir($cacheDir);

        foreach ($compiled as $key => $bucket) {
            if ($key === '__index' || $key === '__names') {
                continue;
            }
            if (!is_string($key) || $key === '') {
                continue;
            }

            if (!preg_match('/^[A-Z]+$/', $key)) {
                continue; // or throw
            }

            $file = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . strtoupper($key) . '.php';
            $this->writePhpReturnFile($file, $bucket);
        }

        $indexFile = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . '__index.php';
        $this->writePhpReturnFile($indexFile, $compiled['__index'] ?? []);

        // Named routes cache (for UrlGenerator)
        $namesFile = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . '__names.php';
        $this->writePhpReturnFile($namesFile, $compiled['__names'] ?? []);

        // Errors cache
        $errorsFile = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . '__errors.php';
        $this->writePhpReturnFile($errorsFile, $errors);
    }

    /* ---------- middleware normalization ---------- */

    /**
     * @param array<int,mixed> $mw
     * @return array<int, array{id:string, params:array<string,string>}>
     */
    private function normalizeMiddlewareList(array $mw): array
    {
        $normalizeParams = static function (array $p): array {
            $out = [];
            foreach ($p as $k => $v) {
                $k = trim((string)$k);
                if ($k === '') continue;

                if (is_bool($v)) {
                    $v = $v ? '1' : '0';
                } elseif ($v === null) {
                    $v = '';
                } elseif (is_scalar($v)) {
                    $v = (string)$v;
                } else {
                    continue; // ignore arrays/objects
                }

                $out[$k] = trim((string)$v);
            }
            ksort($out);
            return $out;
        };

        $out = [];
        $seen = [];

        foreach ($mw as $item) {
            // Legacy string middleware: "auth"
            if (is_string($item)) {
                $id = trim($item);
                if ($id === '') continue;

                $key = $id . '|';
                if (isset($seen[$key])) continue;
                $seen[$key] = true;

                $out[] = ['id' => $id, 'params' => []];
                continue;
            }

            // Structured middleware: ['id'=>'auth','params'=>[...]]
            if (is_array($item)) {
                $id = trim((string)($item['id'] ?? ''));
                if ($id === '') continue;

                $p = $item['params'] ?? [];
                if (!is_array($p)) $p = [];
                $p = $normalizeParams($p);

                $key = $id . '|' . http_build_query($p);
                if (isset($seen[$key])) continue;
                $seen[$key] = true;

                $out[] = ['id' => $id, 'params' => $p];
            }
        }

        return $out;
    }

    /**
     * @param array<int, array{handler:mixed, middleware:mixed}> $errors
     * @return array<int, array{handler:mixed, middleware:array<int,string>}>
     */
    public function normalizeErrors(array $errors): array
    {
        $out = [];

        foreach ($errors as $code => $def) {
            $code = (int)$code;

            $mw = $def['middleware'] ?? [];
            if (is_string($mw)) {
                $mw = [$mw];
            }
            if (!is_array($mw)) {
                $mw = [];
            }

            //$mw = array_values(array_filter(array_map('strval', $mw), static fn($v) => trim((string)$v) !== ''));
            $mw = $this->normalizeMiddlewareList($mw);

            $out[$code] = [
                'handler'    => $def['handler'] ?? null,
                'middleware' => $mw,
            ];
        }

        return $out;
    }


    /* ---------- regex + constraints ---------- */

    /**
     * @return array{0:string,1:array<int,string>}
     */
    private function toRegexWithVars(string $pattern): array
    {
        $out = '';
        $vars = [];
        $offset = 0;

        $re = '/\{([a-zA-Z_][a-zA-Z0-9_]*)(?::([^}]+))?\}/';

        if (preg_match_all($re, $pattern, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $i => $full) {
                [$token, $pos] = $full;

                $out .= preg_quote(substr($pattern, $offset, $pos - $offset), '~');

                $name = $m[1][$i][0];
                $constraint = trim($m[2][$i][0] ?? '');

                $vars[] = $name;

                if ($constraint === '') {
                    $constraint = '[^/]+';
                } else {
                    $constraint = $this->sanitizeConstraint($constraint);
                }

                $out .= '(?P<' . $name . '>' . $constraint . ')';
                $offset = $pos + strlen($token);
            }
        }

        $out .= preg_quote(substr($pattern, $offset), '~');
        $regex = '~^' . $out . '$~';

        // compile-time validation without emitting warnings
        set_error_handler(static fn() => true);
        $ok = preg_match($regex, '');
        restore_error_handler();

        if ($ok === false) {
            throw new \InvalidArgumentException(
                "Invalid route regex compiled from '{$pattern}': {$regex}"
            );
        }

        return [$regex, $vars];
    }

    private function sanitizeConstraint(string $c): string
    {
        // Hardening: disallow delimiter and anchors
        if (str_contains($c, '~') || str_contains($c, '^') || str_contains($c, '$')) {
            throw new \InvalidArgumentException("Invalid constraint: {$c}");
        }
        return $c;
    }

    private function assertRoute(array $r): void
    {
        foreach (['method', 'path', 'handler'] as $k) {
            if (!isset($r[$k])) {
                throw new \InvalidArgumentException("Invalid route definition: missing '{$k}'");
            }
        }
        if (!is_string($r['method']) || trim($r['method']) === '') {
            throw new \InvalidArgumentException("Invalid route definition: method must be non-empty string");
        }
        if (!is_string($r['path']) || $r['path'] === '' || $r['path'][0] !== '/') {
            throw new \InvalidArgumentException("Invalid route definition: path must start with '/'");
        }
    }

    /* ---------- file writing (atomic + OPcache invalidate) ---------- */

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException("Failed to create cache dir: {$dir}");
            }
        }
        if (!is_writable($dir)) {
            throw new \RuntimeException("Cache dir not writable: {$dir}");
        }
    }

    private function writePhpReturnFile(string $file, mixed $data): void
    {
        $php  = "<?php\n";
        $php .= "/**\n";
        $php .= " * Auto-generated route cache.\n";
        $php .= " * Generated at: " . date('c') . "\n";
        $php .= " * DO NOT EDIT MANUALLY.\n";
        $php .= " */\n\n";
        $php .= "return " . var_export($data, true) . ";\n";

        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        file_put_contents($tmp, $php, LOCK_EX);

        // On Windows, rename fails while another request has the target open.
        // Retry briefly instead of deleting the target first: an unlink leaves
        // a window where concurrent requests find no cache file at all.
        $renamed = false;
        for ($i = 0; $i < 20 && !$renamed; $i++) {
            $renamed = @rename($tmp, $file);
            if (!$renamed) usleep(10000);
        }
        if (!$renamed) {
            // Last resort: overwrite in place (the target never disappears).
            @copy($tmp, $file);
            @unlink($tmp);
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
}
