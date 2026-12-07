<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

use Fkrzski\LaravelMcpOps\Enums\Queues\HorizonStatusEnum;

final readonly class QueueStatusDto
{
    /**
     * @param  string|null  $lastHeartbeatAt  The newest heartbeat a master supervisor left, Y-m-d H:i:s; it tells since when an inactive Horizon stopped.
     * @param  int  $failedJobs  The jobs that failed within meta.retention.recentFailedMinutes.
     * @param  list<MasterSupervisorDto>  $masters  The master supervisors with a heartbeat in the last 14 seconds.
     * @param  list<QueueWorkloadDto>  $workload
     */
    public function __construct(
        public QueuesMetaDto $meta,
        public HorizonStatusEnum $status,
        public ?string $lastHeartbeatAt,
        public int $failedJobs,
        public array $masters,
        public array $workload,
        public string $note,
    ) {}
}
