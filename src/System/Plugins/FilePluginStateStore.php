<?php

declare(strict_types=1);

namespace System\Plugins;

/**
 * Stores plugin state in a PHP file that returns an array, for example
 * config/plugins.php:
 *
 *   return [
 *       'installed' => ['agent-app' => '1.0.0'],
 *       'enabled'   => ['agent-app'],
 *   ];
 *
 * A missing file means "nothing installed, nothing enabled". Writes are atomic
 * (temp file + rename), so a crash mid-write never leaves a half-written file.
 */
final class FilePluginStateStore implements PluginStateStore
{
    public function __construct(private string $file)
    {
    }

    public function path(): string
    {
        return $this->file;
    }

    public function load(): array
    {
        $empty = ['installed' => [], 'enabled' => []];
        if (!is_file($this->file)) {
            return $empty;
        }

        $data = require $this->file;
        if (!is_array($data)) {
            throw new PluginException("Plugin state file must return an array: {$this->file}");
        }

        $installed = [];
        foreach ((array)($data['installed'] ?? []) as $slug => $version) {
            if (is_string($slug) && is_string($version)) {
                $installed[$slug] = $version;
            }
        }

        $enabled = [];
        foreach ((array)($data['enabled'] ?? []) as $slug) {
            if (is_string($slug) && !in_array($slug, $enabled, true)) {
                $enabled[] = $slug;
            }
        }

        return ['installed' => $installed, 'enabled' => $enabled];
    }

    public function save(array $state): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new PluginException("Cannot create directory for plugin state: {$dir}");
        }

        $body = "<?php\n\n"
            . "// Managed by the yantra plugin commands. Edit with care.\n"
            . 'return ' . var_export([
                'installed' => $state['installed'],
                'enabled'   => array_values($state['enabled']),
            ], true) . ";\n";

        $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $body, LOCK_EX) === false) {
            throw new PluginException("Cannot write plugin state to {$tmp}");
        }
        // rename() replaces an existing target on Windows as well as POSIX.
        if (!rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new PluginException("Cannot replace plugin state file {$this->file}");
        }
    }
}
