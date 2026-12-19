<?php

declare(strict_types=1);

namespace System\Cli\Commands;

use System\Cli\AbstractCommand;
use System\Cli\Input;
use System\Cli\Output;
use System\Cli\Style;
use System\Plugins\PluginCli;

final class PluginListCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'plugin:list';
    }

    public function description(): string
    {
        return 'List discovered plugins with their install, enable and validation state.';
    }

    public function usage(): array
    {
        return ['yantra plugin:list'];
    }

    public function run(Input $in, Output $out): int
    {
        $m          = PluginCli::manager($out);
        $discovered = $m->discover();
        $installed  = $m->installed();
        $enabled    = $m->enabled();
        $errors     = $m->errors();

        $slugs = array_unique(array_merge(array_keys($discovered), array_keys($installed), $enabled));
        sort($slugs);

        if ($slugs === []) {
            $out->writeln('No plugins found. Plugins live in plugins/<slug>/ with a plugin.php manifest.');
            return 0;
        }

        $out->writeln(sprintf('%-24s %-10s %-10s %-10s %s', 'SLUG', 'VERSION', 'INSTALLED', 'ENABLED', 'STATUS'));
        foreach ($slugs as $slug) {
            $version = $discovered[$slug]->version ?? ($installed[$slug] ?? '-');
            $status  = isset($errors[$slug]) ? Style::err('error: ' . $errors[$slug]) : Style::ok('ok');
            $out->writeln(sprintf(
                '%-24s %-10s %-10s %-10s %s',
                $slug,
                $version,
                isset($installed[$slug]) ? 'yes' : 'no',
                in_array($slug, $enabled, true) ? 'yes' : 'no',
                $status
            ));
        }
        return 0;
    }
}
