<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

/**
 * One queue of a supervisor that works several, such as high,default.
 */
final readonly class SplitQueueDto
{
    /**
     * @param  int  $length  The jobs ready to run now.
     * @param  int  $waitSeconds  How long a job pushed now waits, counting the queues before this one.
     */
    public function __construct(
        public string $queue,
        public int $length,
        public int $waitSeconds,
    ) {}
}
