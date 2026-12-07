<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogCursor;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Monolog\Level;

final readonly class LogQueryDto
{
    /**
     * @param  LogSource<LogFormatEnum::Monolog|LogFormatEnum::Console>  $source
     * @param  Level|null  $minimumLevel  Filters monolog records only, as console lines carry no level.
     */
    public function __construct(
        public LogSource $source,
        public LogPeriod $period,
        public ?Level $minimumLevel,
        public ?string $phrase,
        public int $limit,
        public ?LogCursor $cursor,
    ) {}
}
