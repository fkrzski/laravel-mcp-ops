<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Schedule;

enum RunResultEnum: string
{
    case Done = 'done';
    case Fail = 'fail';
}
