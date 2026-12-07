<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Exceptions\Logs;

use InvalidArgumentException;

/**
 * A period a tool was asked for whose days cannot be read, such as one that starts after it ends.
 */
final class InvalidLogPeriodException extends InvalidArgumentException {}
