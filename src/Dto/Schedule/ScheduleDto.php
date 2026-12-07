<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Schedule;

final readonly class ScheduleDto
{
    /**
     * @param  list<ScheduledTaskDto>  $tasks  In the order the application defines them.
     */
    public function __construct(
        public ScheduleMetaDto $meta,
        public array $tasks,
        public string $note,
    ) {}
}
