<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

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
