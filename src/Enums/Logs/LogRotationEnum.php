<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

enum LogRotationEnum: string
{
    case Daily = 'daily';

    case Caddy = 'caddy';
}
