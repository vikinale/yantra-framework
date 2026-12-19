<?php

declare(strict_types=1);

namespace System\Cli\Commands;

use System\Cli\AbstractCommand;
use System\Cli\Input;
use System\Cli\Output;
use System\Cli\Style;
use System\Plugins\PluginCli;

final class PluginDisableCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'plugin:disable';
    }

    public function description(): string
    {
        return 'Disable a plugin so its routes stop loading. Its data is kept.';
    }

    public function usage(): array
    {
        return ['yantra plugin:disable <slug>'];
    }

    public function run(Input $in, Output $out): int
    {
        $slug = (string)$in->arg(0, '');
        if ($slug === '') {
            $out->writeln(Style::err('Usage: yantra plugin:disable <slug>'));
            return 1;
        }
        return PluginCli::run($out, static function () use ($slug, $out): void {
            PluginCli::manager($out)->disable($slug);
        });
    }
}
