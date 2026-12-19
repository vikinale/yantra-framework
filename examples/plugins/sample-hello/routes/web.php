<?php

declare(strict_types=1);

use System\Core\Routing\RouteCollector;
use SampleHello\Http\HelloController;

return function (RouteCollector $r): void {
    $r->get('/sample-hello', [HelloController::class, 'index']);
};
