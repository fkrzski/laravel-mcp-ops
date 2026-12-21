<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Queries;

final readonly class SlowQueryConfig
{
    /**
     * @param  bool  $record  Whether slow queries are logged at all.
     * @param  int  $thresholdMs  A query that takes longer than this is logged.
     * @param  string|null  $channel  The channel of config/logging.php that gets the records; null writes a file of their own.
     */
    public function __construct(
        public bool $record,
        public int $thresholdMs,
        public ?string $channel,
    ) {}
}
