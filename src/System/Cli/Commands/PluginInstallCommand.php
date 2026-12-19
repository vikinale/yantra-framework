<?php

declare(strict_types=1);

namespace System\Cli\Commands;

use System\Cli\AbstractCommand;
use System\Cli\Input;
use System\Cli\Output;
use System\Cli\Style;
use System\Plugins\PluginCli;

final class PluginInstallCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'plugin:install';
    }

    public function description(): string
    {
        return 'Install a plugin: run its migrations and install handler. Does not enable it.';
    }

    public function usage(): array
    {
        return ['yantra plugin:install <slug>'];
    }

    public function run(Input $in, Output $out): int
    {
        $slug = (string)$in->arg(0, '');
        if ($slug === '') {
            $out->writeln(Style::err('Usage: yantra plugin:install <slug>'));
            return 1;
        }
        return PluginCli::run($out, static function () use ($slug, $out): void {
            PluginCli::manager($out)->install($slug);
        });
    }
}
