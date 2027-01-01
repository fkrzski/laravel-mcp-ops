<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

final readonly class FailedJobGroupsDto
{
    /**
     * @param  list<FailedJobGroupDto>  $groups  In the order asked for, at most limit of them.
     * @param  int  $totalGroups  How many groups the period holds, the ones past limit included.
     */
    public function __construct(
        public FailedJobPeriodMetaDto $meta,
        public array $groups,
        public int $totalGroups,
        public string $note,
    ) {}
}
