<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Contracts\Queues;

/**
 * The heartbeats the master supervisors of Horizon leave, which none of its repositories hands over.
 */
interface HorizonHeartbeats
{
    /**
     * The Unix time of the last heartbeat of each master supervisor, by its name. Horizon forgets a stopped one only once another one runs, so with none running the newest tells when Horizon stopped.
     *
     * @return array<array-key, int>
     */
    public function all(): array;
}
