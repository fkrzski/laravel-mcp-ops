<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use LogicException;

/**
 * An invokable condition of a scheduled task: the schedule tool must never call it.
 */
final class MaintenanceWindow
{
    public function __invoke(): bool
    {
        throw new LogicException('The condition of a task was called.');
    }
}
