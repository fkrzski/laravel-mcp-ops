<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

final readonly class FailedJobsDto
{
    /**
     * @param  int  $total  The jobs that failed within meta.retention.failedMinutes.
     * @param  list<FailedJobDto>  $jobs  Newest first.
     * @param  int|null  $nextCursor  The cursor of the next page of older jobs; null once none is left.
     */
    public function __construct(
        public QueuesMetaDto $meta,
        public int $total,
        public array $jobs,
        public ?int $nextCursor,
        public string $note,
    ) {}
}
