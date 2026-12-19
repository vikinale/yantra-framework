<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins;

use PHPUnit\Framework\TestCase;
use System\Core\Container;
use System\Plugins\FilePluginStateStore;
use System\Plugins\PluginException;
use System\Plugins\PluginManager;

final class PluginManagerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/yantra-plugins-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/plugins', 0777, true);
        mkdir($this->root . '/config', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->root);
    }

    // ---- zero-plugin behaviour -------------------------------------------

    public function testNoPluginsFolderIsAbsolutelyInert(): void
    {
        $this->rrmdir($this->root . '/plugins');
        $m = $this->manager();

        $this->assertSame([], $m->activate());
        $this->assertSame([], $m->routeFiles('web'));
        $this->assertSame([], $m->routeFiles('api'));
        $this->assertSame([], $m->diFiles());
        $this->assertSame([], $m->hookFiles());
        $this->assertSame([], $m->viewNamespaces());
        $this->assertSame([], $m->errors());
        $this->assertFileDoesNotExist($this->root . '/config/plugins.php', 'nothing should be written');
    }

    public function testFolderWithoutEnableStateLoadsNothing(): void
    {
        $this->makePlugin('pt-alpha');
        $m = $this->manager();

        $this->assertSame([], $m->activate(), 'a discovered but never-installed plugin must not load');
        $this->assertSame([], $m->errors());
    }

    // ---- lifecycle -------------------------------------------------------

    public function testInstallEnableDisableKeepsDataAndRoundTrips(): void
    {
        $slug = 'pt-alpha';
        $this->makePlugin($slug, [
            'routes' => ['web' => 'routes/web.php'],
            'di'     => 'config/di.php',
            'install'   => $this->ns($slug) . 'Lifecycle\\Install',
            'disable'   => $this->ns($slug) . 'Lifecycle\\Disable',
        ], $this->standardFiles($slug));
        $m = $this->manager();

        $m->install($slug);
        $this->assertTrue($m->isInstalled($slug));
        $this->assertFalse($m->isEnabled($slug));
        $this->assertSame([], $m->routeFiles('web'), 'install alone must not activate routes');

        $m->enable($slug);
        $this->assertTrue($m->isEnabled($slug));
        $this->assertCount(1, $m->routeFiles('web'));
        $this->assertCount(1, $m->diFiles());

        $m->disable($slug);
        $this->assertFalse($m->isEnabled($slug));
        $this->assertSame([], $m->routeFiles('web'));
        $this->assertTrue($m->isInstalled($slug), 'disable must keep the install record');
        $this->assertContains('install', $this->events($slug));
        $this->assertContains('disable', $this->events($slug));
    }

    public function testEnableRequiresInstall(): void
    {
        $this->makePlugin('pt-alpha');
        $this->expectException(PluginException::class);
        $this->manager()->enable('pt-alpha');
    }

    public function testEnableIsIdempotent(): void
    {
        $slug = 'pt-alpha';
        $this->makePlugin($slug, [], $this->standardFiles($slug));
        $m = $this->manager();
        $m->install($slug);
        $m->enable($slug);
        $m->enable($slug);
        $this->assertSame([$slug], $this->manager()->enabled());
    }

    public function testUninstallWithoutPurgeKeepsDataAndPurgeFlagIsPassed(): void
    {
        $slug = 'pt-alpha';
        $this->makePlugin($slug, [
            'install'   => $this->ns($slug) . 'Lifecycle\\Install',
            'uninstall' => $this->ns($slug) . 'Lifecycle\\Uninstall',
        ], $this->standardFiles($slug));
        $m = $this->manager();
        $m->install($slug);
        $m->enable($slug);

        $m->uninstall($slug, false);
        $this->assertFalse($m->isInstalled($slug));
        $this->assertFalse($m->isEnabled($slug), 'uninstall must disable first');
        $this->assertContains('uninstall purge=0', $this->events($slug));

        $m->install($slug);
        $m->uninstall($slug, true);
        $this->assertContains('uninstall purge=1', $this->events($slug));
    }

    public function testUpgradePassesVersionsAndRefusesDowngrade(): void
    {
        $slug = 'pt-alpha';
        $dir  = $this->makePlugin($slug, [
            'version' => '1.0.0',
            'upgrade' => $this->ns($slug) . 'Lifecycle\\Upgrade',
        ], $this->standardFiles($slug));
        $m = $this->manager();
        $m->install($slug);

        $this->writeManifest($dir, ['version' => '2.0.0', 'upgrade' => $this->ns($slug) . 'Lifecycle\\Upgrade']
            + $this->baseManifest($slug, $this->ns($slug)));
        $m->upgrade($slug);
        $this->assertSame('2.0.0', $this->manager()->installed()[$slug]);
        $this->assertContains('upgrade 1.0.0 2.0.0', $this->events($slug));

        $this->writeManifest($dir, ['version' => '1.0.0'] + $this->baseManifest($slug, $this->ns($slug)));
        $this->expectException(PluginException::class);
        $this->manager()->upgrade($slug);
    }

    // ---- dependencies and conflicts -------------------------------------

    public function testDependenciesLoadFirstAndDependentCannotBeDisabledWhileNeeded(): void
    {
        $a = 'pt-alpha';
        $b = 'pt-beta';
        $this->makePlugin($b, [], $this->standardFiles($b));
        $this->makePlugin($a, ['requires' => ['yantra' => '>=0.1.0', 'php' => '>=8.0', 'plugins' => [$b]]],
            $this->standardFiles($a));
        $m = $this->manager();
        $m->install($b);
        $m->install($a);
        $m->enable($b);
        $m->enable($a);

        $order = array_map(fn ($x) => $x->slug, $this->manager()->activate());
        $this->assertSame([$b, $a], $order);

        $this->expectException(PluginException::class);
        $m->disable($b);
    }

    public function testEnableRefusesMissingDependency(): void
    {
        $a = 'pt-alpha';
        $b = 'pt-beta';
        $this->makePlugin($b, [], $this->standardFiles($b));
        $this->makePlugin($a, ['requires' => ['yantra' => '>=0.1.0', 'php' => '>=8.0', 'plugins' => [$b]]],
            $this->standardFiles($a));
        $m = $this->manager();
        $m->install($b);
        $m->install($a);

        $this->expectException(PluginException::class);
        $m->enable($a);
    }

    public function testConflictingPluginsCannotBothBeEnabled(): void
    {
        $a = 'pt-alpha';
        $b = 'pt-beta';
        $this->makePlugin($a, ['conflicts' => [$b]], $this->standardFiles($a));
        $this->makePlugin($b, [], $this->standardFiles($b));
        $m = $this->manager();
        $m->install($a);
        $m->install($b);
        $m->enable($a);

        $this->expectException(PluginException::class);
        $m->enable($b);
    }

    public function testCycleIsReportedNotThrown(): void
    {
        $a = 'pt-alpha';
        $b = 'pt-beta';
        $this->makePlugin($a, ['requires' => ['yantra' => '>=0.1.0', 'php' => '>=8.0', 'plugins' => [$b]]], $this->standardFiles($a));
        $this->makePlugin($b, ['requires' => ['yantra' => '>=0.1.0', 'php' => '>=8.0', 'plugins' => [$a]]], $this->standardFiles($b));
        $this->writeState(['installed' => [$a => '1.0.0', $b => '1.0.0'], 'enabled' => [$a, $b]]);

        $m = $this->manager();
        $this->assertSame([], $m->activate());
        $this->assertNotEmpty($m->errors());
    }

    // ---- manifest validation --------------------------------------------

    public function testBrokenManifestIsRecordedAndSkipped(): void
    {
        $good = 'pt-good';
        $bad  = 'pt-bad';
        $this->makePlugin($good, [], $this->standardFiles($good));
        $this->makePlugin($bad, ['version' => 'not-a-version'], []);
        $m = $this->manager();
        $m->install($good);
        $this->writeState(['installed' => [$good => '1.0.0', $bad => '1.0.0'], 'enabled' => [$good, $bad]]);

        $m = $this->manager();
        $active = array_map(fn ($x) => $x->slug, $m->activate());
        $this->assertSame([$good], $active, 'the good plugin still loads');
        $this->assertArrayHasKey($bad, $m->errors());
    }

    public function testManifestPathCannotEscapePluginFolder(): void
    {
        $slug = 'pt-alpha';
        $this->makePlugin($slug, ['routes' => ['web' => '../../config/plugins.php']], []);
        $this->writeState(['installed' => [$slug => '1.0.0'], 'enabled' => [$slug]]);

        $m = $this->manager();
        $this->assertSame([], $m->activate());
        $this->assertStringContainsString('escapes', $m->errors()[$slug] ?? '');
    }

    public function testSlugMustMatchFolderName(): void
    {
        $dir = $this->root . '/plugins/pt-folder';
        mkdir($dir . '/src', 0777, true);
        file_put_contents($dir . '/plugin.php', "<?php\nreturn " . var_export($this->baseManifest('pt-other', 'PluginTest\\Other\\'), true) . ";\n");

        $this->assertArrayHasKey('pt-folder', $this->manager()->validate());
        $this->assertNotEmpty($this->manager()->validate()['pt-folder']);
    }

    public function testViewNamespaceClashKeepsFirstPlugin(): void
    {
        $a = 'pt-alpha';
        $b = 'pt-beta';
        $this->makePlugin($a, ['views' => ['shared' => 'views']], $this->standardFiles($a) + ['views/x.php' => '<?php']);
        $this->makePlugin($b, ['views' => ['shared' => 'views']], $this->standardFiles($b) + ['views/x.php' => '<?php']);
        $m = $this->manager();
        $m->install($a);
        $m->install($b);
        $m->enable($a);
        $m->enable($b);

        $m2 = $this->manager();
        $ns = $m2->viewNamespaces();
        $this->assertSame($this->norm($this->root) . '/plugins/' . $a . '/views', $ns['shared']);
        $this->assertArrayHasKey($b, $m2->errors());
    }

    // ---- contributions and container -------------------------------------

    public function testCoreContainerBindingsWinOverPluginBindings(): void
    {
        $slug = 'pt-alpha';
        $this->makePlugin($slug, ['di' => 'config/di.php'], array_merge($this->standardFiles($slug), [
            'config/di.php' => <<<'PHP'
<?php
return [
    'Core\Service' => fn () => 'plugin-value',
    'Plugin\Only'  => fn () => 'plugin-only',
];
PHP,
        ]));
        $m = $this->manager();
        $m->install($slug);
        $m->enable($slug);

        $c = new Container();
        $c->addDefinitions(['Core\Service' => fn () => 'core-value']);
        $this->manager()->registerDi($c);

        $this->assertSame('core-value', $c->get('Core\Service'));
        $this->assertSame('plugin-only', $c->get('Plugin\Only'));
    }

    public function testRouteFilesFollowLoadOrderPerScope(): void
    {
        $a = 'pt-alpha';
        $this->makePlugin($a, ['routes' => ['web' => 'routes/web.php']], $this->standardFiles($a));
        $m = $this->manager();
        $m->install($a);
        $m->enable($a);

        $files = $this->manager()->routeFiles('web');
        $this->assertSame([$this->norm($this->root) . '/plugins/' . $a . '/routes/web.php'], $files);
        $this->assertSame([], $this->manager()->routeFiles('api'));
    }

    public function testStateFileIsAtomicallyWrittenAndReadBack(): void
    {
        $store = new FilePluginStateStore($this->root . '/config/plugins.php');
        $store->save(['installed' => ['pt-alpha' => '1.2.3'], 'enabled' => ['pt-alpha']]);

        $this->assertSame(
            ['installed' => ['pt-alpha' => '1.2.3'], 'enabled' => ['pt-alpha']],
            $store->load()
        );
        $this->assertSame([], glob($this->root . '/config/*.tmp') ?: [], 'no temp files left behind');
    }

    public function testVersionConstraints(): void
    {
        $this->assertTrue(PluginManager::satisfies('8.3.0', '>=8.1'));
        $this->assertFalse(PluginManager::satisfies('8.0.0', '>=8.1'));
        $this->assertTrue(PluginManager::satisfies('0.1.1', '*'));
        $this->assertTrue(PluginManager::satisfies('1.2.3', '=1.2.3'));
        $this->assertTrue(PluginManager::satisfies('1.2.3', '1.2.3'));
        $this->assertFalse(PluginManager::satisfies('2.0.0', '<2.0.0'));
    }

    // ---- helpers ---------------------------------------------------------

    private function manager(): PluginManager
    {
        return PluginManager::forBasePath($this->root, null, static function (string $m): void {
            // Silence logs in tests; assertions use errors() instead.
        });
    }

    /** Manifest paths are stored with forward slashes (realpath, normalised). */
    private function norm(string $path): string
    {
        return str_replace('\\', '/', (string)realpath($path));
    }

    private function ns(string $slug): string
    {
        return 'PluginTest\\' . str_replace(' ', '', ucwords(str_replace('-', ' ', $slug))) . '\\';
    }

    /** @return array<string,mixed> */
    private function baseManifest(string $slug, string $ns): array
    {
        return [
            'slug'      => $slug,
            'name'      => $slug,
            'version'   => '1.0.0',
            'namespace' => $ns,
            'requires'  => ['yantra' => '>=0.1.0', 'php' => '>=8.0'],
        ];
    }

    /**
     * @param array<string,mixed> $extra
     */
    private function makePlugin(string $slug, array $extra = [], array $files = []): string
    {
        $ns  = $this->ns($slug);
        $dir = $this->root . '/plugins/' . $slug;
        mkdir($dir . '/src', 0777, true);
        $this->writeManifest($dir, $extra + $this->baseManifest($slug, $ns));
        foreach ($files as $rel => $content) {
            $path = $dir . '/' . $rel;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, str_replace('{{NS}}', $ns, $content));
        }
        return $dir;
    }

    /** @param array<string,mixed> $manifest */
    private function writeManifest(string $dir, array $manifest): void
    {
        file_put_contents($dir . '/plugin.php', "<?php\nreturn " . var_export($manifest, true) . ";\n");
    }

    /** @param array{installed: array<string,string>, enabled: list<string>} $state */
    private function writeState(array $state): void
    {
        (new FilePluginStateStore($this->root . '/config/plugins.php'))->save($state);
    }

    /** Lifecycle handlers and a route/DI pair, all writing to events.log. */
    private function standardFiles(string $slug): array
    {
        return [
            'routes/web.php' => "<?php\nreturn function (\$r): void {};\n",
            'config/di.php'  => "<?php\nreturn [];\n",
            'src/Lifecycle/Install.php' => <<<'PHP'
<?php
namespace {{NS}}Lifecycle;
final class Install {
    public function __invoke(\System\Plugins\PluginContext $ctx): void {
        file_put_contents($ctx->dir() . '/events.log', "install\n", FILE_APPEND);
    }
}
PHP,
            'src/Lifecycle/Uninstall.php' => <<<'PHP'
<?php
namespace {{NS}}Lifecycle;
final class Uninstall {
    public function __invoke(\System\Plugins\PluginContext $ctx): void {
        file_put_contents($ctx->dir() . '/events.log', 'uninstall purge=' . ($ctx->purge() ? '1' : '0') . "\n", FILE_APPEND);
    }
}
PHP,
            'src/Lifecycle/Upgrade.php' => <<<'PHP'
<?php
namespace {{NS}}Lifecycle;
final class Upgrade {
    public function __invoke(\System\Plugins\PluginContext $ctx): void {
        file_put_contents($ctx->dir() . '/events.log', 'upgrade ' . $ctx->fromVersion() . ' ' . $ctx->toVersion() . "\n", FILE_APPEND);
    }
}
PHP,
            'src/Lifecycle/Disable.php' => <<<'PHP'
<?php
namespace {{NS}}Lifecycle;
final class Disable {
    public function __invoke(\System\Plugins\PluginContext $ctx): void {
        file_put_contents($ctx->dir() . '/events.log', "disable\n", FILE_APPEND);
    }
}
PHP,
        ];
    }

    /** @return list<string> lines written by lifecycle handlers */
    private function events(string $slug): array
    {
        $file = $this->root . '/plugins/' . $slug . '/events.log';
        if (!is_file($file)) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode("\n", (string)file_get_contents($file)))));
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
