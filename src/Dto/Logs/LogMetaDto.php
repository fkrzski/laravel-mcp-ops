<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

final readonly class LogMetaDto
{
    /**
     * @param  string|null  $oldestDay  The day of the oldest entry the source still holds.
     * @param  list<string>  $masks  The built-in masks applied to the text.
     * @param  int  $customMasks  How many masks of the application's own were applied too.
     */
    public function __construct(
        public string $source,
        public string $from,
        public string $until,
        public ?string $oldestDay,
        public array $masks,
        public int $customMasks,
    ) {}
}
