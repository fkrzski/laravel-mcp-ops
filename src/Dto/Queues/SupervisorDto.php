<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

final readonly class SupervisorDto
{
    /**
     * @param  string  $status  running or paused, as Horizon stores it.
     * @param  array<array-key, int>  $processes  The worker processes of each connection:queue it works.
     */
    public function __construct(
        public string $name,
        public string $status,
        public array $processes,
    ) {}
}
