<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Schedule;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use DateTimeInterface;
use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogReadDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledEventDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledTaskDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRunDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleSkipDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\TaskRunsDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\ReadStepEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\SkipReasonEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\TaskStatusEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleRecordCollector;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleRunCollector;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleSource;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;

final readonly class ScheduleService
{
    private const string NOTE = 'The tasks of the scheduler, in the order the application defines them. Every time is in meta.timezone, as the log writes it; timezone is the one the cron expression of the task is read in. lastRun is the newest Running line schedule:run wrote for the task to meta.source: when it started, whether it ended done or fail and how long it took. result and duration are null while the run is still going or when the log holds no end that fits it, as schedule:work can write the end of a long run on a line of its own; for a task inBackground they only tell that it started. status is on_time when the log holds a run since the task was last due more than %d minutes ago, late when it does not, and never_seen when the log holds no run of the task at all. A filtered task runs only when its when() or skip() conditions allow, which are never called here, and an otherEnvironment task does not run in this environment, so neither is ever late. An onOneServer task may have run on another server, whose log is not read here. Tasks with the same command, or callbacks with the same description, share their runs. Reading stops once every task was found or after %s of log: then meta.incomplete is true and never_seen only covers what is newer than meta.readBackTo. lastSkip and history are null, as only the records of the run recorder of this package tell them.';

    private const string RECORDS_NOTE = 'The tasks of the scheduler, in the order the application defines them. Every time is in meta.timezone, as the log writes it; timezone is the one the cron expression of the task is read in. The runs and skips come from the records the run recorder wrote to meta.source. lastRun is the newest run: when it started, whether it ended done or fail and how long it took, to the second for a task inBackground. result and duration are null while the run is still going, or when it was killed before it could log its end. lastSkip is the newest time since lastRun started that the task was due but did not run, null without one. Its reason is condition_not_met when a when() or skip() of the task said no or a run before it still held the lock of withoutOverlapping(), overlapping when another process took that lock at the same moment, paused, ran_on_another_server, or null where Laravel told none. status tells about the time the task was last due more than %d minutes ago: on_time when it has run since, or was skipped since by a condition of its own or because it ran on another server, late when neither, such as with a paused scheduler or a lock that was never released, and never_seen when the log holds neither a run nor a skip of it. An otherEnvironment task does not run in this environment, so it is never late. history, null without from and until, sums up the runs that started from meta.from until meta.until: runs counts them all, failed those that failed, unfinished those without an end, still going or killed, and skipped the skips; p50Ms and maxMs are the times of the runs that ended, by the nearest rank, and lastFailedAt is when the newest failed run ended. lastRun, lastSkip and status never depend on from and until. Tasks with the same command, or callbacks with the same description, share their runs. Reading stops once every task was found and the period was read, or after %s of log: then meta.incomplete is true, and never_seen and history only cover what is newer than meta.readBackTo.';

    /**
     * @param  string  $environment  The one the application runs in, which tasks limited to other environments skip.
     */
    public function __construct(
        private ScheduleLoaderService $scheduleLoaderService,
        private LogReaderService $logReaderService,
        private LogRedactionService $logRedactionService,
        private MonologRecordService $monologRecordService,
        private ScheduleSource $source,
        private LogLimits $limits,
        private ScheduleConfig $config,
        private string $environment,
    ) {}

    /**
     * @param  LogPeriod|null  $period  The days history counts, in a source that holds the records of the run recorder; null counts none.
     *
     * @throws InvalidLogConfigException
     * @throws UnreadableLogException
     */
    public function schedule(?LogPeriod $period = null): ScheduleDto
    {
        $source = $this->source->resolve();
        $recorded = $this->source->holdsRecords();
        $events = $this->scheduleLoaderService->events();
        [$runs, $read] = $this->runs($source, $events, $period);
        $tasks = [];

        foreach ($events as $event) {
            $tasks[] = $this->task($event, $runs[$event->logKey] ?? new TaskRunsDto, $recorded);
        }

        return new ScheduleDto(
            meta: new ScheduleMetaDto(
                ...$this->logRedactionService->maskMeta(),
                source: $read->source,
                timezone: date_default_timezone_get(),
                from: $recorded ? $period?->from?->toDateString() : null,
                until: $recorded ? $period?->until->toDateString() : null,
                oldestDay: $read->oldestDay,
                incomplete: $read->incomplete,
                readBackTo: $read->readBackTo,
            ),
            tasks: $tasks,
            note: sprintf($recorded ? self::RECORDS_NOTE : self::NOTE, $this->config->toleranceMinutes, $this->limits->scanBudget()),
        );
    }

    /**
     * Read back from the end of the log until the newest run of every task was found and the period was read.
     *
     * @param  LogSource<LogFormatEnum::Monolog|LogFormatEnum::Console>  $source
     * @param  list<ScheduledEventDto>  $events
     * @return array{array<array-key, TaskRunsDto>, LogReadDto} The runs by log key, and how far the read got.
     *
     * @throws UnreadableLogException
     */
    private function runs(LogSource $source, array $events, ?LogPeriod $period): array
    {
        $logKeys = array_map(static fn (ScheduledEventDto $event): string => $event->logKey, $events);
        $lines = new ScheduleRunCollector($logKeys);
        $records = new ScheduleRecordCollector($logKeys, $period, $this->monologRecordService);

        $read = $this->logReaderService->read($source, LogPeriod::wholeLog(), null, static function (MonologRecordDto|ConsoleLineDto $record) use ($lines, $records): ReadStepEnum {
            if ($record instanceof MonologRecordDto) {
                $records->add($record);
                $done = $records->isDone($record->day);
            } else {
                $lines->add($record);
                $done = $lines->foundAll();
            }

            return $done ? ReadStepEnum::StopAfter : ReadStepEnum::Continue;
        });

        $runs = $source->format === LogFormatEnum::Monolog
            ? $records->runs()
            : array_map(static fn (ScheduleRunDto $lastRun): TaskRunsDto => new TaskRunsDto($lastRun), $lines->runs());

        return [$runs, $read];
    }

    private function task(ScheduledEventDto $event, TaskRunsDto $runs, bool $recorded): ScheduledTaskDto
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
            lastRun: $runs->lastRun,
            lastSkip: array_first($runs->skips),
            status: match (true) {
                ! $runs->lastRun instanceof ScheduleRunDto && $runs->skips === [] => TaskStatusEnum::NeverSeen,
                // Only the records tell a run a condition skipped from a missing one.
                $otherEnvironment, $event->filtered && ! $recorded => TaskStatusEnum::OnTime,
                // The last time the task was due before the tolerance; a run or a skip of it can only come after it.
                $this->isOnTime($event, $runs, $this->logTime($expression->getPreviousRunDate($now->subMinutes($this->config->toleranceMinutes), allowCurrentDate: true, timeZone: $event->timezone))) => TaskStatusEnum::OnTime,
                default => TaskStatusEnum::Late,
            },
            history: $runs->history,
        );
    }

    private function isOnTime(ScheduledEventDto $event, TaskRunsDto $runs, string $dueAt): bool
    {
        if ($runs->lastRun instanceof ScheduleRunDto && $runs->lastRun->startedAt >= $dueAt) {
            return true;
        }

        return array_any($runs->skips, fn (ScheduleSkipDto $skip): bool => $skip->at >= $dueAt && $this->isExpected($event, $skip));
    }

    /**
     * Whether the task was meant not to run: not when only a lock of withoutOverlapping() or a paused scheduler can have kept it.
     */
    private function isExpected(ScheduledEventDto $event, ScheduleSkipDto $skip): bool
    {
        return match ($skip->reason) {
            SkipReasonEnum::RanOnAnotherServer => true,
            SkipReasonEnum::ConditionNotMet => $event->filtered,
            SkipReasonEnum::Paused, SkipReasonEnum::Overlapping => false,
            null => $event->filtered || $event->onOneServer,
        };
    }

    /**
     * As schedule:run writes its times: in the timezone of the application, which every string here compares in.
     */
    private function logTime(DateTimeInterface $time): string
    {
        return CarbonImmutable::instance($time)->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s');
    }
}
