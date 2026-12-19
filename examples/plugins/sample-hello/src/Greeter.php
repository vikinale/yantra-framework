<?php

declare(strict_types=1);

namespace SampleHello;

final class Greeter
{
    public function __construct(private string $prefix)
    {
    }

    public function greet(string $name): string
    {
        return $this->prefix . ', ' . $name . '!';
    }
}
