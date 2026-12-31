<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Schedule;

/**
 * Why a due task did not run: the reasons of ScheduledTaskSkipReason, which Laravel has since 13.41, and overlapping.
 */
enum SkipReasonEnum: string
{
    /** A when() or skip() of the task, or withoutOverlapping() while a run before it still held the lock. */
    case ConditionNotMet = 'condition_not_met';

    case Paused = 'paused';

    case RanOnAnotherServer = 'ran_on_another_server';

    /** Another process took the lock of withoutOverlapping() right before the run did. */
    case Overlapping = 'overlapping';
}
