<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

/**
 * The metrics of one queue or one job.
 */
final readonly class MeasuredMetricsDto
{
    /**
     * @param  string  $name  The queue, or the masked display name of the job.
     * @param  int  $throughput  The jobs that ran since the last snapshot.
     * @param  float  $runtimeMs  Their average runtime.
     * @param  list<MetricsSnapshotDto>  $snapshots  Oldest first.
     */
    public function __construct(
        public string $name,
        public int $throughput,
        public float $runtimeMs,
        public array $snapshots,
    ) {}
}
