<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queries;

use Fkrzski\LaravelMcpOps\Dto\Logs\LogPeriodMetaDto;

final readonly class QueryGroupsDto
{
    /**
     * @param  list<QueryGroupDto>  $groups  In the order asked for, at most limit of them.
     * @param  int  $totalGroups  How many groups the period holds, the ones past limit included.
     */
    public function __construct(
        public LogPeriodMetaDto $meta,
        public array $groups,
        public int $totalGroups,
        public string $note,
    ) {}
}
