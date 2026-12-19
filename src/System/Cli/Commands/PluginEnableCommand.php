<?php

declare(strict_types=1);

namespace System\Cli\Commands;

use System\Cli\AbstractCommand;
use System\Cli\Input;
use System\Cli\Output;
use System\Cli\Style;
use System\Plugins\PluginCli;

final class PluginEnableCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'plugin:enable';
    }

    public function description(): string
    {
        return 'Enable an installed plugin so its routes, hooks and views load.';
    }

    public function usage(): array
    {
        return ['yantra plugin:enable <slug>'];
    }

    public function run(Input $in, Output $out): int
    {
        $slug = (string)$in->arg(0, '');
        if ($slug === '') {
            $out->writeln(Style::err('Usage: yantra plugin:enable <slug>'));
            return 1;
        }
        return PluginCli::run($out, static function () use ($slug, $out): void {
            PluginCli::manager($out)->enable($slug);
        });
    }
}
