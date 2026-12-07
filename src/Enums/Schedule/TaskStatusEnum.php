<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Schedule;

/**
 * Whether a scheduled task ran when it was last due, as the log of the scheduler tells it.
 */
enum TaskStatusEnum: string
{
    /** The log holds a run since the task was last due, or the task has conditions the tool cannot judge. */
    case OnTime = 'on_time';

    /** The task was due longer ago than the tolerance, and the log holds no run since then. */
    case Late = 'late';

    /** The log holds no run of the task at all. */
    case NeverSeen = 'never_seen';
}
