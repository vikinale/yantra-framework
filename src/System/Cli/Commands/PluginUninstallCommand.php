<?php

declare(strict_types=1);

namespace System\Cli\Commands;

use System\Cli\AbstractCommand;
use System\Cli\Input;
use System\Cli\Output;
use System\Cli\Style;
use System\Plugins\PluginCli;

final class PluginUninstallCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'plugin:uninstall';
    }

    public function description(): string
    {
        return 'Uninstall a plugin (disabling it first). Data is kept unless --purge is given.';
    }

    public function usage(): array
    {
        return [
            'yantra plugin:uninstall <slug>',
            'yantra plugin:uninstall <slug> --purge --force',
        ];
    }

    public function run(Input $in, Output $out): int
    {
        $slug  = (string)$in->arg(0, '');
        $purge = $in->hasOption('purge');

        if ($slug === '') {
            $out->writeln(Style::err('Usage: yantra plugin:uninstall <slug> [--purge --force]'));
            return 1;
        }
        if ($purge && !$in->hasOption('force')) {
            $out->writeln(Style::err("--purge deletes '{$slug}' data permanently. Re-run with --force to confirm."));
            return 1;
        }

        return PluginCli::run($out, static function () use ($slug, $purge, $out): void {
            PluginCli::manager($out)->uninstall($slug, $purge);
        });
    }
}
