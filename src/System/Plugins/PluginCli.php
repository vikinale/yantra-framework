<?php

declare(strict_types=1);

namespace System\Plugins;

use System\Cli\Output;
use System\Cli\Style;
use System\Database\ConnectionResolver;
use System\Database\Database;

/**
 * Shared helpers for the plugin:* console commands.
 */
final class PluginCli
{
    /** Plugin manager for the current project, wired to the org DB when one is configured. */
    public static function manager(Output $out): PluginManager
    {
        $base = defined('BASEPATH') ? (string)constant('BASEPATH') : (string)getcwd();
        $db = self::database();

        $manager = PluginManager::forBasePath(
            $base,
            $db,
            static function (string $message) use ($out): void {
                $out->writeln(Style::warn($message));
            },
        );
        $manager->setNotifier(static function (string $message) use ($out): void {
            $out->writeln(Style::ok($message));
        });
        return $manager;
    }

    /** Run a lifecycle action, printing a clean error instead of a stack trace. */
    public static function run(Output $out, callable $fn): int
    {
        try {
            $fn();
            return 0;
        } catch (PluginException $e) {
            $out->writeln(Style::err('Error: ' . $e->getMessage()));
            return 1;
        }
    }

    private static function database(): ?Database
    {
        try {
            return ConnectionResolver::get();
        } catch (\Throwable) {
            return null;
        }
    }
}
