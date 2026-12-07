<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

final readonly class LogPageDto
{
    /**
     * @param  list<LogEntryDto>  $entries  Newest first.
     * @param  string|null  $nextCursor  Null once nothing older is left.
     */
    public function __construct(
        public LogMetaDto $meta,
        public array $entries,
        public ?string $nextCursor,
        public string $note,
    ) {}
}
