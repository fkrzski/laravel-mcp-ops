<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums;

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Health\HealthTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\ExceptionsTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\LogEntriesTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Queries\SlowQueriesTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Queues\FailedJobsTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Queues\QueuesTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Requests\RequestsTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Schedule\ScheduleTool;
use Laravel\Mcp\Server\Tool;

enum ToolEnum: string
{
    case LogEntries = 'log-entries';
    case Exceptions = 'exceptions';
    case Schedule = 'schedule';
    case Health = 'health';
    case Queues = 'queues';
    case Requests = 'requests';
    case SlowQueries = 'slow-queries';
    case FailedJobs = 'failed-jobs';

    /**
     * The formats of the log sources the tool reads. log-entries leaves caddy and combined out: their lines hold the address, the headers and the query string of a request, so requests only counts them.
     *
     * @return list<LogFormatEnum>
     */
    public function formats(): array
    {
        return match ($this) {
            self::LogEntries, self::Schedule => [LogFormatEnum::Monolog, LogFormatEnum::Console],
            self::Exceptions, self::SlowQueries => [LogFormatEnum::Monolog],
            self::Requests => [LogFormatEnum::Caddy, LogFormatEnum::Combined],
            self::Health, self::Queues, self::FailedJobs => [],
        };
    }

    /**
     * @return class-string<Tool>
     */
    public function tool(): string
    {
        return match ($this) {
            self::LogEntries => LogEntriesTool::class,
            self::Exceptions => ExceptionsTool::class,
            self::Schedule => ScheduleTool::class,
            self::Health => HealthTool::class,
            self::Queues => QueuesTool::class,
            self::Requests => RequestsTool::class,
            self::SlowQueries => SlowQueriesTool::class,
            self::FailedJobs => FailedJobsTool::class,
        };
    }
}
