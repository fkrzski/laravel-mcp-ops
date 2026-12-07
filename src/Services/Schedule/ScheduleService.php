<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Schedule;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use DateTimeInterface;
use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogReadDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledEventDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledTaskDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRunDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\ReadStepEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\TaskStatusEnum;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleRunCollector;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;

/**
 * Tells for every task of the scheduler when it runs next and when it last ran, from the output schedule:run writes, for the schedule MCP tool.
 */
final readonly class ScheduleService
{
    /** Filled with the tolerance and the MB reading takes at most; one literal, so no sentence of it can go missing. */
    private const string NOTE = 'The tasks of the scheduler, in the order the application defines them. Every time is in meta.timezone, as the log writes it; timezone is the one the cron expression of the task is read in. lastRun is the newest Running line schedule:run wrote for the task to meta.source: when it started, whether it ended done or fail and how long it took. result and duration are null while the run is still going or when the log holds no end that fits it, as schedule:work can write the end of a long run on a line of its own; for a task inBackground they only tell that it started. status is on_time when the log holds a run since the task was last due more than %d minutes ago, late when it does not, and never_seen when the log holds no run of the task at all. A filtered task runs only when its when() or skip() conditions allow, which are never called here, and an otherEnvironment task does not run in this environment, so neither is ever late. An onOneServer task may have run on another server, whose log is not read here. Tasks with the same command, or callbacks with the same description, share their runs. Reading stops once every task was found or after %s of log: then meta.incomplete is true and never_seen only covers what is newer than meta.readBackTo.';

    private const string SOURCE_ERROR = 'mcp-ops.schedule.source must name a source of mcp-ops.sources in the console format, which holds the output of schedule:run.';

    /**
     * @param  string  $environment  The one the application runs in, which tasks limited to other environments skip.
     */
    public function __construct(
        private ScheduleLoaderService $scheduleLoaderService,
        private LogReaderService $logReaderService,
        private LogRedactionService $logRedactionService,
        private LogSources $sources,
        private LogLimits $limits,
        private ScheduleConfig $config,
        private string $environment,
    ) {}

    /**
     * @throws InvalidLogConfigException
     * @throws UnreadableLogException
     */
    public function schedule(): ScheduleDto
    {
        try {
            $source = $this->sources->for(ToolEnum::Schedule)->resolve((string) $this->config->source);
        } catch (InvalidLogConfigException) {
            throw new InvalidLogConfigException(self::SOURCE_ERROR);
        }

        $events = $this->scheduleLoaderService->events();
        [$runs, $read] = $this->lastRuns($source, $events);
        $tasks = [];

        foreach ($events as $event) {
            $tasks[] = $this->task($event, $runs[$event->logKey] ?? null);
        }

        return new ScheduleDto(
            meta: new ScheduleMetaDto(
                ...$this->logRedactionService->maskMeta(),
                source: $read->source,
                timezone: date_default_timezone_get(),
                oldestDay: $read->oldestDay,
                incomplete: $read->incomplete,
                readBackTo: $read->readBackTo,
            ),
            tasks: $tasks,
            note: sprintf(self::NOTE, $this->config->toleranceMinutes, $this->limits->scanBudget()),
        );
    }

    /**
     * The newest run of each log key, read back from the end of the log until every key was found.
     *
     * @param  LogSource<LogFormatEnum::Console>  $source
     * @param  list<ScheduledEventDto>  $events
     * @return array{array<string, ScheduleRunDto>, LogReadDto} The runs by log key, and how far the read got.
     *
     * @throws UnreadableLogException
     */
    private function lastRuns(LogSource $source, array $events): array
    {
        $collector = new ScheduleRunCollector(array_map(static fn (ScheduledEventDto $event): string => $event->logKey, $events));

        $read = $this->logReaderService->read($source, LogPeriod::wholeLog(), null, static function (ConsoleLineDto $consoleLine) use ($collector): ReadStepEnum {
            $collector->add($consoleLine);

            return $collector->foundAll() ? ReadStepEnum::StopAfter : ReadStepEnum::Continue;
        });

        return [$collector->runs(), $read];
    }

    private function task(ScheduledEventDto $event, ?ScheduleRunDto $lastRun): ScheduledTaskDto
    {
        $now = CarbonImmutable::now();
        $expression = new CronExpression($event->expression);
        $otherEnvironment = $event->environments !== [] && ! in_array($this->environment, $event->environments, true);

        return new ScheduledTaskDto(
            description: $event->description === null ? null : $this->logRedactionService->redact($event->description),
            command: $event->command === null ? null : $this->logRedactionService->redact($event->command),
            expression: $event->expression,
            timezone: $event->timezone,
            nextRun: $this->logTime($expression->getNextRunDate($now, timeZone: $event->timezone)),
            withoutOverlapping: $event->withoutOverlapping,
            onOneServer: $event->onOneServer,
            inBackground: $event->inBackground,
            environments: $event->environments,
            filtered: $event->filtered,
            otherEnvironment: $otherEnvironment,
            lastRun: $lastRun,
            status: match (true) {
                ! $lastRun instanceof ScheduleRunDto => TaskStatusEnum::NeverSeen,
                $event->filtered, $otherEnvironment => TaskStatusEnum::OnTime,
                // The last time the task was due before the tolerance; a run of it can only start after it.
                $lastRun->startedAt >= $this->logTime($expression->getPreviousRunDate($now->subMinutes($this->config->toleranceMinutes), allowCurrentDate: true, timeZone: $event->timezone)) => TaskStatusEnum::OnTime,
                default => TaskStatusEnum::Late,
            },
        );
    }

    /**
     * As schedule:run writes its times: in the timezone of the application, which every string here compares in.
     */
    private function logTime(DateTimeInterface $time): string
    {
        return CarbonImmutable::instance($time)->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s');
    }
}
