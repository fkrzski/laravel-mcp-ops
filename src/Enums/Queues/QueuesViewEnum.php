<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Queues;

enum QueuesViewEnum: string
{
    case Status = 'status';

    case Failed = 'failed';

    case Metrics = 'metrics';
}
