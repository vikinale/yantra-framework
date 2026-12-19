<?php

declare(strict_types=1);

namespace SampleHello\Lifecycle;

use System\Plugins\PluginContext;

final class Disable
{
    public function __invoke(PluginContext $ctx): void
    {
        $ctx->log('disabled');
    }
}
