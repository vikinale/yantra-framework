<?php

declare(strict_types=1);

namespace System\Plugins;

use RuntimeException;

/**
 * Raised for any plugin problem: invalid manifest, missing dependency,
 * conflict, failed lifecycle handler, illegal state transition.
 *
 * The loader catches these per plugin so one broken plugin never stops the
 * application from booting.
 */
final class PluginException extends RuntimeException
{
}
