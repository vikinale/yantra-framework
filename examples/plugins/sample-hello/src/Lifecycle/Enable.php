<?php

declare(strict_types=1);

namespace SampleHello\Lifecycle;

use System\Plugins\PluginContext;

final class Enable
{
    public function __invoke(PluginContext $ctx): void
    {
        $ctx->log('enabled');
    }
}
