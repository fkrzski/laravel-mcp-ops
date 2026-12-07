<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

final readonly class MasterSupervisorDto
{
    /**
     * @param  string  $name  The host it runs on and a random suffix, as Horizon names it.
     * @param  string|null  $environment  The one whose supervisors of horizon.environments it started.
     * @param  string  $status  running or paused, as Horizon stores it.
     * @param  int  $processes  The worker processes of all its supervisors.
     * @param  int|null  $secondsSinceHeartbeat  Null when its heartbeat could not be read.
     * @param  list<SupervisorDto>  $supervisors
     */
    public function __construct(
        public string $name,
        public ?string $environment,
        public string $status,
        public int $processes,
        public ?int $secondsSinceHeartbeat,
        public array $supervisors,
    ) {}
}
