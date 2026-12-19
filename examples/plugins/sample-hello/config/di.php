<?php

declare(strict_types=1);

return [
    \SampleHello\Greeter::class => fn () => new \SampleHello\Greeter('Hello'),
];
