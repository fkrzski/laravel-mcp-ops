<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Queues;

/**
 * What the queues tool reads of Horizon.
 */
enum QueuesViewEnum: string
{
    /** The master supervisors with their supervisors, and the workload of each queue. */
    case Status = 'status';

    /** The failed jobs Horizon keeps, newest first, a page at a time. */
    case Failed = 'failed';

    /** The throughput and runtime of each queue and job, with the snapshots of horizon:snapshot. */
    case Metrics = 'metrics';
}
