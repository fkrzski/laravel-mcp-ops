<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

final readonly class LogEntryDto
{
    /**
     * @param  string  $time  As the log writes it. A console line without its own timestamp carries the one of the line before it.
     * @param  string|null  $level  Null for console lines.
     */
    public function __construct(
        public string $time,
        public ?string $level,
        public string $text,
    ) {}
}
