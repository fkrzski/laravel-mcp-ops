<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Schedule;

/**
 * How a run ended, as schedule:run writes it after the run.
 */
enum RunResultEnum: string
{
    case Done = 'done';
    case Fail = 'fail';
}
