<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Mcp\Tools\Schedule;

use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleService;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\Support\ToolAccess;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name(ToolEnum::Schedule->value)]
#[Description('Lists the tasks of the scheduler of this application: what each one runs, its cron expression, when it runs next, and its last run as the log of the scheduler tells it, with whether it failed and how long it took. Marks the tasks that are late or that the log never saw run. Start here to find out whether a scheduled task ran, then read the log of the scheduler with log-entries.')]
#[IsReadOnly]
#[IsIdempotent]
final class ScheduleTool extends Tool
{
    public function __construct(private readonly ScheduleConfig $config) {}

    /**
     * Switched off in mcp-ops.tools, without the ability set in mcp-ops.ability or without mcp-ops.schedule.source, the user neither sees the tool nor calls it.
     */
    public function shouldRegister(ToolAccess $toolAccess): bool
    {
        return $toolAccess->allows(ToolEnum::Schedule, sourceAvailable: $this->config->source !== null);
    }

    public function handle(ScheduleService $scheduleService): Response
    {
        try {
            return Response::json($scheduleService->schedule());
        } catch (InvalidLogConfigException|UnreadableLogException $exception) {
            return Response::error($exception->getMessage());
        }
    }
}
