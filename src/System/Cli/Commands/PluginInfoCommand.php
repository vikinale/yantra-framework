<?php

declare(strict_types=1);

namespace System\Cli\Commands;

use System\Cli\AbstractCommand;
use System\Cli\Input;
use System\Cli\Output;
use System\Cli\Style;
use System\Plugins\PluginCli;
use System\Plugins\PluginException;

final class PluginInfoCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'plugin:info';
    }

    public function description(): string
    {
        return 'Show one plugin\'s manifest, contributions and state.';
    }

    public function usage(): array
    {
        return ['yantra plugin:info <slug>'];
    }

    public function run(Input $in, Output $out): int
    {
        $slug = (string)$in->arg(0, '');
        if ($slug === '') {
            $out->writeln(Style::err('Usage: yantra plugin:info <slug>'));
            return 1;
        }

        $m = PluginCli::manager($out);
        try {
            $mf = $m->manifest($slug);
        } catch (PluginException $e) {
            $out->writeln(Style::err($e->getMessage()));
            return 1;
        }

        $out->writeln(Style::bold("{$mf->name} ({$mf->slug}) {$mf->version}"));
        if ($mf->description !== '') {
            $out->writeln($mf->description);
        }
        $out->writeln('Path:       ' . $mf->dir);
        $out->writeln('Namespace:  ' . $mf->namespace);
        $out->writeln('Requires:   yantra ' . $mf->requiresYantra . ', php ' . $mf->requiresPhp
            . ($mf->requiresPlugins ? ', plugins ' . implode(', ', $mf->requiresPlugins) : ''));
        $out->writeln('Conflicts:  ' . ($mf->conflicts ? implode(', ', $mf->conflicts) : 'none'));
        $out->writeln('Routes:     ' . ($mf->routes ? implode(', ', array_keys($mf->routes)) : 'none'));
        $out->writeln('DI:         ' . ($mf->di ?? 'none'));
        $out->writeln('Hooks:      ' . ($mf->hooks ?? 'none'));
        $out->writeln('Lang:       ' . ($mf->lang ?? 'none'));
        $out->writeln('Views:      ' . ($mf->views ? implode(', ', array_keys($mf->views)) : 'none'));
        $out->writeln('Migrations: ' . ($mf->migrations ?? 'none'));
        $out->writeln('Lifecycle:  ' . ($mf->lifecycle ? implode(', ', array_keys($mf->lifecycle)) : 'none'));
        $installed = $m->installed();
        $out->writeln('State:      installed=' . (isset($installed[$slug]) ? $installed[$slug] : 'no')
            . ', enabled=' . ($m->isEnabled($slug) ? 'yes' : 'no'));
        return 0;
    }
}
