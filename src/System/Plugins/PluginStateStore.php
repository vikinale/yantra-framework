<?php

declare(strict_types=1);

namespace System\Plugins;

/**
 * Persists which plugins are installed (and at what version) and which are
 * enabled. The framework ships FilePluginStateStore; an application that wants
 * the state in its database can implement this interface instead.
 */
interface PluginStateStore
{
    /**
     * @return array{installed: array<string,string>, enabled: list<string>}
     *         installed: slug => installed version; enabled: slugs in saved order
     */
    public function load(): array;

    /**
     * @param array{installed: array<string,string>, enabled: list<string>} $state
     */
    public function save(array $state): void;
}
