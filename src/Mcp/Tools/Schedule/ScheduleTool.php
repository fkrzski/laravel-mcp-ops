<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Mcp\Tools\Schedule;

use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleService;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleSource;
use Fkrzski\LaravelMcpOps\Support\ToolAccess;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name(ToolEnum::Schedule->value)]
#[Description('Lists the tasks of the scheduler of this application: what each one runs, its cron expression, when it runs next, and its last run as the log of the scheduler tells it, with whether it failed and how long it took. Marks the tasks that are late or that the log never saw run. Where the application records the runs of its tasks, also tells when and why a task was skipped, and takes from and until to count over a period how often each task ran, failed, was skipped or never finished and how long it took. Start here to find out whether a scheduled task ran, then read the log of the scheduler with log-entries.')]
#[IsReadOnly]
#[IsIdempotent]
final class ScheduleTool extends Tool
{
    public function __construct(
        private readonly ScheduleConfig $config,
        private readonly ScheduleSource $source,
    ) {}

    public function shouldRegister(ToolAccess $toolAccess): bool
    {
        return $toolAccess->allows(ToolEnum::Schedule, sourceAvailable: $this->config->source !== null);
    }

    public function handle(Request $request, ScheduleService $scheduleService): Response
    {
        try {
            return Response::json($scheduleService->schedule($this->period($request)));
        } catch (InvalidLogConfigException|InvalidLogPeriodException|UnreadableLogException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        if (! $this->source->holdsRecords()) {
            return [];
        }

        return [
            'from' => $schema->string()
                ->description('Start of the period history counts the runs of each task over: '.LogPeriod::forms().'. Defaults to the start of the day of until. Without from and until history is null. meta.oldestDay tells the oldest day the log still holds.'),
            'until' => $schema->string()
                ->description('End of the period, in the same forms, counting all of the day, minute or second it names. Defaults to today. lastRun, lastSkip and status always tell the state right now.'),
        ];
    }

    /**
     * @throws InvalidLogPeriodException
     */
    private function period(Request $request): ?LogPeriod
    {
        if (! $this->source->holdsRecords()) {
            return null;
        }

        // Both arguments are optional, and none of these rules applies to an argument left out.
        $request->validate(LogPeriod::rules(), LogPeriod::MESSAGES);

        $from = $request->string('from')->value();
        $until = $request->string('until')->value();

        return $from === '' && $until === '' ? null : LogPeriod::fromInput($from, $until);
    }
}
