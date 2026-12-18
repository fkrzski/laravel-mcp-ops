<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Queues;

enum HorizonStatusEnum: string
{
    case Running = 'running';

    case Paused = 'paused';

    case Inactive = 'inactive';
}
