<?php

declare(strict_types=1);

namespace System\Cli\Commands;

use System\Cli\AbstractCommand;
use System\Cli\Input;
use System\Cli\Output;
use System\Cli\Style;
use System\Plugins\PluginCli;

final class PluginUpgradeCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'plugin:upgrade';
    }

    public function description(): string
    {
        return 'Upgrade an installed plugin to the version in its folder.';
    }

    public function usage(): array
    {
        return ['yantra plugin:upgrade <slug>'];
    }

    public function run(Input $in, Output $out): int
    {
        $slug = (string)$in->arg(0, '');
        if ($slug === '') {
            $out->writeln(Style::err('Usage: yantra plugin:upgrade <slug>'));
            return 1;
        }
        return PluginCli::run($out, static function () use ($slug, $out): void {
            PluginCli::manager($out)->upgrade($slug);
        });
    }
}
