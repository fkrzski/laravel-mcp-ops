<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Requests;

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Requests\RequestSortEnum;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;

final readonly class RequestQueryDto
{
    /**
     * @param  LogSource<LogFormatEnum::Caddy|LogFormatEnum::Combined>  $source
     */
    public function __construct(
        public LogSource $source,
        public LogPeriod $period,
        public RequestSortEnum $sort,
        public int $limit,
    ) {}
}
