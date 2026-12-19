<?php

declare(strict_types=1);

/*
 * Test bootstrap. Loads THIS checkout's src/ and Tests/ ahead of any copy of
 * the framework that the vendor autoloader points at (for example a vendored
 * copy inside another project).
 *
 * BASEPATH is NOT defined here: tests that boot an Application define it
 * themselves inside a separate process.
 *
 * Order matters: Composer prepends its own autoloader, so ours must be
 * registered AFTER requiring vendor/autoload.php to run first.
 */

$root = dirname(__DIR__);


$autoload = $root . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
}

spl_autoload_register(static function (string $class) use ($root): void {
    $map = [
        'System\\' => $root . '/src/System/',
        'Tests\\'  => $root . '/Tests/',
    ];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
}, true, true);
