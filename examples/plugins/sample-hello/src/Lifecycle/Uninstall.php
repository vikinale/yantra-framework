<?php

declare(strict_types=1);

namespace SampleHello\Lifecycle;

use System\Plugins\PluginContext;

final class Uninstall
{
    public function __invoke(PluginContext $ctx): void
    {
        $ctx->log($ctx->purge() ? 'uninstalled (purge requested, nothing stored)' : 'uninstalled');
    }
}
