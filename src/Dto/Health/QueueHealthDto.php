<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class QueueHealthDto
{
    /**
     * The numbers are null when reading the queue failed.
     *
     * @param  int|null  $size  Pending, delayed and reserved jobs together.
     * @param  int|null  $oldestPendingSeconds  How long the oldest pending job has waited; null without one, or on a driver that does not tell.
     * @param  string|null  $error  The class of the exception reading the queue failed with.
     */
    public function __construct(
        public string $connection,
        public string $queue,
        public ?int $size,
        public ?int $pending,
        public ?int $delayed,
        public ?int $reserved,
        public ?int $oldestPendingSeconds,
        public ?string $error,
    ) {}
}
