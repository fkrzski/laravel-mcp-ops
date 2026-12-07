<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

/**
 * What horizon:snapshot stored for the jobs that ran since the snapshot before it.
 */
final readonly class MetricsSnapshotDto
{
    /**
     * @param  string  $time  Y-m-d H:i:s.
     * @param  int|null  $throughput  The jobs that ran; null when none had run.
     * @param  float|null  $runtimeMs  Their average runtime.
     * @param  int|null  $waitSeconds  How long a job pushed then would have waited; queues alone have it.
     */
    public function __construct(
        public string $time,
        public ?int $throughput,
        public ?float $runtimeMs,
        public ?int $waitSeconds,
    ) {}
}
