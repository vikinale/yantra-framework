<?php

declare(strict_types=1);

namespace System\Plugins;

use System\Database\Database;

/**
 * Passed to every lifecycle handler (install, enable, disable, upgrade,
 * uninstall). Handlers are invoked as `(new $class())($context)`.
 */
final class PluginContext
{
    /** @var callable|null */
    private $logger;

    public function __construct(
        private PluginManifest $manifest,
        private ?Database $db,
        private bool $purge = false,
        private ?string $fromVersion = null,
        private ?string $toVersion = null,
        ?callable $logger = null,
    ) {
        $this->logger = $logger;
    }

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function slug(): string
    {
        return $this->manifest->slug;
    }

    public function version(): string
    {
        return $this->manifest->version;
    }

    /** Absolute path of the plugin folder. */
    public function dir(): string
    {
        return $this->manifest->dir;
    }

    /** True only during `plugin:uninstall --purge`. Handlers drop their data when this is true. */
    public function purge(): bool
    {
        return $this->purge;
    }

    /** Version before an upgrade (null for other lifecycle events). */
    public function fromVersion(): ?string
    {
        return $this->fromVersion;
    }

    /** Version after an upgrade (null for other lifecycle events). */
    public function toVersion(): ?string
    {
        return $this->toVersion;
    }

    /**
     * The org database connection. Throws when the application has none, so
     * handlers that need data fail loudly instead of silently doing nothing.
     */
    public function db(): Database
    {
        if ($this->db === null) {
            throw new PluginException("Plugin '{$this->slug()}' needs a database but none is configured.");
        }
        return $this->db;
    }

    public function log(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)("[plugin:{$this->slug()}] {$message}");
        }
    }
}
