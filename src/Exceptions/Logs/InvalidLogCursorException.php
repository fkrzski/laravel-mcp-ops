<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Exceptions\Logs;

use InvalidArgumentException;

/**
 * A log-entries cursor that is malformed, points outside the requested source and days, or at a file rotated away or cut short since.
 */
final class InvalidLogCursorException extends InvalidArgumentException {}
