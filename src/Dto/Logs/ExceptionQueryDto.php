<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

use Fkrzski\LaravelMcpOps\Enums\Logs\ExceptionSortEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Monolog\Level;

final readonly class ExceptionQueryDto
{
    /**
     * @param  LogSource<LogFormatEnum::Monolog>  $source
     */
    public function __construct(
        public LogSource $source,
        public LogPeriod $period,
        public Level $minimumLevel,
        public ExceptionSortEnum $sort,
        public int $limit,
    ) {}
}
