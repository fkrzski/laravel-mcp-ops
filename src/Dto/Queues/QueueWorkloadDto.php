<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

final readonly class QueueWorkloadDto
{
    /**
     * @param  string  $queue  As a supervisor works it, so several queues joined by commas work as one.
     * @param  int  $length  The jobs ready to run now.
     * @param  int  $waitSeconds  How long Horizon expects the processes to take to clear the queue.
     * @param  int  $processes  The worker processes that work it.
     * @param  list<SplitQueueDto>|null  $splitQueues  Each queue of several joined by commas; null for one queue.
     */
    public function __construct(
        public string $queue,
        public int $length,
        public int $waitSeconds,
        public int $processes,
        public ?array $splitQueues,
    ) {}
}
