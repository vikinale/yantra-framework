<?php

declare(strict_types=1);

namespace System\Cli\Commands;

use System\Cli\AbstractCommand;
use System\Cli\Input;
use System\Cli\Output;
use System\Cli\Style;
use System\Plugins\PluginCli;

final class PluginValidateCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'plugin:validate';
    }

    public function description(): string
    {
        return 'Check every plugin manifest and its compatibility without changing any state (CI-safe).';
    }

    public function usage(): array
    {
        return ['yantra plugin:validate'];
    }

    public function run(Input $in, Output $out): int
    {
        $report = PluginCli::manager($out)->validate();
        if ($report === []) {
            $out->writeln('No plugins to validate.');
            return 0;
        }

        $failed = 0;
        foreach ($report as $slug => $problems) {
            if ($problems === []) {
                $out->writeln(Style::ok("ok    {$slug}"));
                continue;
            }
            $failed++;
            foreach ($problems as $problem) {
                $out->writeln(Style::err("FAIL  {$slug}: {$problem}"));
            }
        }
        return $failed === 0 ? 0 : 1;
    }
}
