<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

/**
 * A failed job as the store of queue.failed holds it, so its parts still need masking.
 */
final readonly class StoredFailedJobDto
{
    /**
     * @param  string  $id  The one queue:retry takes.
     * @param  string|null  $name  The display name in its payload; null when that cannot be read.
     * @param  string  $exception  As PHP prints it.
     * @param  string  $failedAt  Y-m-d H:i:s in the time zone of the application.
     * @param  int  $bytes  How much of it was read.
     */
    public function __construct(
        public string $id,
        public ?string $name,
        public string $connection,
        public string $queue,
        public string $exception,
        public string $failedAt,
        public int $bytes,
    ) {}
}
