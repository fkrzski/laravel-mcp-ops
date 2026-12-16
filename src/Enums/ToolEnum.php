<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums;

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Health\HealthTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\ExceptionsTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\LogEntriesTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Queues\QueuesTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Requests\RequestsTool;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Schedule\ScheduleTool;
use Laravel\Mcp\Server\Tool;

/**
 * The tools of the package, by the name a client calls them and mcp-ops.tools switches them by.
 */
enum ToolEnum: string
{
    case LogEntries = 'log-entries';
    case Exceptions = 'exceptions';
    case Schedule = 'schedule';
    case Health = 'health';
    case Queues = 'queues';
    case Requests = 'requests';

    /**
     * The formats of the log sources the tool reads. log-entries leaves caddy and combined out: their lines hold the address, the headers and the query string of a request, so requests only counts them.
     *
     * @return list<LogFormatEnum>
     */
    public function formats(): array
    {
        return match ($this) {
            self::LogEntries => [LogFormatEnum::Monolog, LogFormatEnum::Console],
            self::Exceptions => [LogFormatEnum::Monolog],
            self::Requests => [LogFormatEnum::Caddy, LogFormatEnum::Combined],
            self::Schedule => [LogFormatEnum::Console],
            self::Health, self::Queues => [],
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
        };
    }
}
