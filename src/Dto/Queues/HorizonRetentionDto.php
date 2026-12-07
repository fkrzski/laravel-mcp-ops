<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

/**
 * How far back Horizon keeps what the tool reads, from horizon.trim and horizon.metrics.trim_snapshots.
 */
final readonly class HorizonRetentionDto
{
    /**
     * @param  int  $failedMinutes  How long a failed job is kept, so how far back the failed view reaches.
     * @param  int  $recentFailedMinutes  The period the failedJobs count of the status view covers.
     * @param  int  $jobSnapshots  How many snapshots of each job Horizon keeps.
     * @param  int  $queueSnapshots  How many snapshots of each queue Horizon keeps.
     */
    public function __construct(
        public int $failedMinutes,
        public int $recentFailedMinutes,
        public int $jobSnapshots,
        public int $queueSnapshots,
    ) {}
}
