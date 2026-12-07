<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

final readonly class QueueMetricsDto
{
    /**
     * @param  string|null  $lastSnapshotAt  When horizon:snapshot last ran, Y-m-d H:i:s; null without any snapshot.
     * @param  list<MeasuredMetricsDto>  $queues
     * @param  list<MeasuredMetricsDto>  $jobs  The busiest first, by the jobs that ran since the oldest snapshot.
     * @param  int  $totalJobs  How many jobs Horizon measures, of which jobs lists the busiest.
     */
    public function __construct(
        public QueuesMetaDto $meta,
        public ?string $lastSnapshotAt,
        public array $queues,
        public array $jobs,
        public int $totalJobs,
        public string $note,
    ) {}
}
