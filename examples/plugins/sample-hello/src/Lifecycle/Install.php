<?php

declare(strict_types=1);

namespace SampleHello\Lifecycle;

use System\Plugins\PluginContext;

final class Install
{
    public function __invoke(PluginContext $ctx): void
    {
        $ctx->log('installed (no schema to create)');
    }
}
