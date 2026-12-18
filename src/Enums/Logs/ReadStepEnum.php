<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

enum ReadStepEnum
{
    case Continue;

    case StopBefore;

    case StopAfter;
}
