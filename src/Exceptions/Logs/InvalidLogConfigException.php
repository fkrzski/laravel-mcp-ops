<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Exceptions\Logs;

use InvalidArgumentException;

/**
 * A log source in mcp-ops.sources the tool cannot read as configured.
 */
final class InvalidLogConfigException extends InvalidArgumentException {}
