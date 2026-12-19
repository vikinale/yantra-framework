<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use System\Core\Application;
use System\Core\Container;
use System\Hooks;
use System\Plugins\PluginManager;

/**
 * Exercises the shipped examples/plugins/sample-hello plugin end to end:
 * the lifecycle through PluginManager, and the contributions through a real
 * Application boot.
 */
final class SamplePluginTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/yantra-sample-' . bin2hex(random_bytes(5));
        mkdir($this->project . '/config', 0777, true);
        mkdir($this->project . '/App/Views', 0777, true);
        $this->copyDir(self::sourceDir(), $this->project . '/plugins/sample-hello');
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->project);
    }

    public function testLifecycleThroughManager(): void
    {
        $logs = [];
        $m = PluginManager::forBasePath($this->project, null, static function (string $msg) use (&$logs): void {
            $logs[] = $msg;
        });

        $this->assertSame([], $m->validate()['sample-hello'] ?? ['missing'], 'manifest must validate');

        $m->install('sample-hello');
        $this->assertTrue($m->isInstalled('sample-hello'));
        $this->assertFalse($m->isEnabled('sample-hello'));

        $m->enable('sample-hello');
        $this->assertTrue($m->isEnabled('sample-hello'));
        $this->assertCount(1, $this->manager()->routeFiles('web'));
        $this->assertArrayHasKey('sample-hello', $this->manager()->viewNamespaces());

        $m->disable('sample-hello');
        $this->assertSame([], $this->manager()->routeFiles('web'));
        $this->assertTrue($this->manager()->isInstalled('sample-hello'), 'disable keeps install record');

        $m->uninstall('sample-hello');
        $this->assertFalse($this->manager()->isInstalled('sample-hello'));

        $joined = implode("\n", $logs);
        $this->assertStringContainsString('[plugin:sample-hello] installed', $joined);
        $this->assertStringContainsString('[plugin:sample-hello] enabled', $joined);
        $this->assertStringContainsString('[plugin:sample-hello] disabled', $joined);
        $this->assertStringContainsString('[plugin:sample-hello] uninstalled', $joined);
    }

    #[RunInSeparateProcess]
    public function testAppBootWiresEveryContribution(): void
    {
        // Boot in an isolated process, so BASEPATH can point at the temp project.
        define('BASEPATH', $this->project);
        define('APPPATH', $this->project . '/App');

        $m = PluginManager::forBasePath($this->project);
        $m->install('sample-hello');
        $m->enable('sample-hello');

        $core = $this->project . '/core-routes.php';
        file_put_contents($core, "<?php return function (\$r): void { \$r->get('/core', fn () => 'core'); };\n");

        $app = Application::create('testing');
        $app->initRoutes(['web' => [$core]]);
        $app->boot();

        // Route: contributed to the web scope, and compiled into the route cache.
        $this->assertContains(
            str_replace('\\', '/', (string)realpath($this->project . '/plugins/sample-hello/routes/web.php')),
            array_map(fn ($f) => str_replace('\\', '/', $f), $app->plugins()->routeFiles('web'))
        );
        $cached = '';
        foreach (glob($this->project . '/storage/cache/routes/web/*') ?: [] as $f) {
            $cached .= (string)file_get_contents($f);
        }
        $this->assertStringContainsString('/sample-hello', $cached);

        // View namespace and rendering.
        $this->assertTrue($app->view()->exists('sample-hello::hello'));
        $html = $app->view()->render('sample-hello::hello', ['name' => 'Ada']);
        $this->assertStringContainsString('Ada', $html);

        // Hook listener registered at boot.
        $this->assertTrue(Hooks::getInstance()->hasAction('sample_hello.greet'));

        // Service binding, resolved through the application container.
        $container = $this->container($app);
        $this->assertSame('Hello, Grace!', $container->get(\SampleHello\Greeter::class)->greet('Grace'));

        // Translations are exposed for the application to load.
        $this->assertContains(
            str_replace('\\', '/', (string)realpath($this->project . '/plugins/sample-hello/lang')),
            array_map(fn ($d) => str_replace('\\', '/', $d), $app->plugins()->langDirs())
        );
    }

    #[RunInSeparateProcess]
    public function testDisabledPluginContributesNothing(): void
    {
        define('BASEPATH', $this->project);
        define('APPPATH', $this->project . '/App');

        $m = PluginManager::forBasePath($this->project);
        $m->install('sample-hello');
        $m->enable('sample-hello');
        $m->disable('sample-hello');

        $core = $this->project . '/core-routes.php';
        file_put_contents($core, "<?php return function (\$r): void { \$r->get('/core', fn () => 'core'); };\n");

        $app = Application::create('testing');
        $app->initRoutes(['web' => [$core]]);
        $app->boot();

        $this->assertSame([], $app->plugins()->routeFiles('web'));
        $this->assertFalse($app->view()->exists('sample-hello::hello'));
        $this->assertFalse(Hooks::getInstance()->hasAction('sample_hello.greet'));
    }

    private function manager(): PluginManager
    {
        return PluginManager::forBasePath($this->project, null, static function (string $msg): void {
        });
    }

    private function container(Application $app): Container
    {
        $prop = new \ReflectionProperty($app, 'container');
        /** @var Container $c */
        $c = $prop->getValue($app);
        return $c;
    }

    private static function sourceDir(): string
    {
        return dirname(__DIR__, 3) . '/examples/plugins/sample-hello';
    }

    private function copyDir(string $src, string $dst): void
    {
        mkdir($dst, 0777, true);
        foreach (scandir($src) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $src . '/' . $entry;
            $to = $dst . '/' . $entry;
            is_dir($from) ? $this->copyDir($from, $to) : copy($from, $to);
        }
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
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
