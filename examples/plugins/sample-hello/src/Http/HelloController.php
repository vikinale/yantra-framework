<?php

declare(strict_types=1);

namespace SampleHello\Http;

use SampleHello\Greeter;

final class HelloController
{
    public function __construct(private Greeter $greeter)
    {
    }

    public function index(): string
    {
        return $this->greeter->greet('world');
    }
}
