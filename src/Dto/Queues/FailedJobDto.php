<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

/**
 * A failed job without its arguments, which carry the data of the people it ran for.
 */
final readonly class FailedJobDto
{
    /**
     * @param  string  $id  The ID Horizon shows the job under.
     * @param  string|null  $name  The masked display name of the job.
     * @param  string|null  $failedAt  Y-m-d H:i:s.
     * @param  list<string>  $tags  Masked, with the key of every model tag replaced under the user_ids mask.
     * @param  string|null  $exception  Masked and cut short as a monolog entry of log-entries.
     */
    public function __construct(
        public string $id,
        public ?string $name,
        public ?string $connection,
        public ?string $queue,
        public ?string $failedAt,
        public array $tags,
        public ?string $exception,
    ) {}
}
