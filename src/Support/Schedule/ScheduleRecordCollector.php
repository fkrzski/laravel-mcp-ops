<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Schedule;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRecordDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRunDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleSkipDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\TaskRunsDto;
use Fkrzski\LaravelMcpOps\Enums\Schedule\RunResultEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\RunStateEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\SkipReasonEnum;
use Fkrzski\LaravelMcpOps\Recorders\ScheduleRunRecorder;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Illuminate\Support\InteractsWithTime;

/**
 * Collects the newest run of each task, its skips since then and its runs of a period from the records of the run recorder, handed over newest first; it keeps what one read found, so each read takes a new one.
 */
final class ScheduleRecordCollector
{
    use InteractsWithTime;

    private const string TIME = 'Y-m-d H:i:s';

    /** @var array<array-key, int> The tasks whose newest run was not read yet. */
    private array $pending;

    /** @var array<array-key, ScheduleRunDto> */
    private array $lastRuns = [];

    /** @var array<array-key, array<string, ScheduleSkipDto>> The newest skip of each task for each reason since its last run started. */
    private array $skips = [];

    /** @var array<array-key, array<int, ScheduleRecordDto>> The ends of each task whose start was not read yet, newest first. */
    private array $ends = [];

    /** @var array<array-key, RunTally> The runs and skips of each task within the period; empty without one. */
    private array $tallies = [];

    private readonly ?string $from;

    private readonly ?string $until;

    private readonly ?string $earliest;

    /**
     * @param  list<string>  $tasks  The names of the tasks, as TaskName tells them.
     * @param  LogPeriod|null  $period  The period history counts; null counts none.
     */
    public function __construct(
        private readonly array $tasks,
        ?LogPeriod $period,
        private readonly MonologRecordService $monologRecordService,
    ) {
        $this->pending = array_flip($tasks);
        $this->from = $period?->start();
        $this->until = $period?->end();
        $this->earliest = $period?->earliest();

        if ($period instanceof LogPeriod) {
            foreach ($tasks as $task) {
                $this->tallies[$task] = new RunTally;
            }
        }
    }

    public function add(MonologRecordDto $monologRecord): void
    {
        $record = $this->scheduleRecord($monologRecord);

        if (! $record instanceof ScheduleRecordDto || ! in_array($record->task, $this->tasks, true)) {
            return;
        }

        $tally = $record->at >= $this->from && $record->at <= $this->until ? $this->tallies[$record->task] ?? null : null;

        if ($record->state === RunStateEnum::Started) {
            $this->addRun($record, $this->endOf($record), $tally);

            return;
        }

        if ($record->state === RunStateEnum::Skipped) {
            $this->addSkip($record);
            $tally?->addSkip();
        }

        if ($record->state !== RunStateEnum::Skipped || $record->startedAt !== null) {
            $this->ends[$record->task][] = $record;
        }
    }

    /**
     * Whether no older record can add anything, once the records of this time are being read.
     */
    public function isDone(string $time): bool
    {
        return $this->pending === [] && ($this->tallies === [] || $time < $this->earliest);
    }

    /**
     * @return array<array-key, TaskRunsDto> By the name of the task.
     */
    public function runs(): array
    {
        $runs = [];

        foreach ($this->tasks as $task) {
            $runs[$task] = new TaskRunsDto(
                lastRun: $this->lastRuns[$task] ?? null,
                skips: array_values($this->skips[$task] ?? []),
                history: ($this->tallies[$task] ?? null)?->history(),
            );
        }

        return $runs;
    }

    private function addSkip(ScheduleRecordDto $skip): void
    {
        if (isset($this->pending[$skip->task])) {
            $this->skips[$skip->task][$skip->reason->value ?? 'none'] ??= new ScheduleSkipDto($skip->at, $skip->reason);
        }
    }

    private function addRun(ScheduleRecordDto $start, ?ScheduleRecordDto $end, ?RunTally $tally): void
    {
        // It was turned away right after its start, so it never ran.
        if ($end?->state === RunStateEnum::Skipped) {
            return;
        }

        $ms = $end instanceof ScheduleRecordDto ? $end->ms ?? $this->msBetween($start->at, $end->at) : null;
        $failed = $end?->state === RunStateEnum::Failed;

        if (isset($this->pending[$start->task])) {
            unset($this->pending[$start->task]);

            $this->lastRuns[$start->task] = $ms === null
                ? new ScheduleRunDto($start->at, null, null)
                : new ScheduleRunDto($start->at, $failed ? RunResultEnum::Fail : RunResultEnum::Done, $this->runTimeForHumans(0, $ms / 1000));
        }

        $tally?->addRun($ms, $failed ? $end->at : null);
    }

    /**
     * The end that names the start, which can be written in the second after the one it names, or else the one nearest to it of a task in background, which names none.
     */
    private function endOf(ScheduleRecordDto $start): ?ScheduleRecordDto
    {
        return $this->takeEnd($start->task, $start->at)
            ?? $this->takeEnd($start->task, CarbonImmutable::parse($start->at)->subSecond()->format(self::TIME))
            ?? $this->takeEnd($start->task, null);
    }

    /**
     * An end goes to one run only.
     */
    private function takeEnd(string $task, ?string $startedAt): ?ScheduleRecordDto
    {
        $ends = $this->ends[$task] ?? [];
        $index = array_find_key(array_reverse($ends, true), static fn (ScheduleRecordDto $end): bool => $end->startedAt === $startedAt);

        if ($index === null) {
            return null;
        }

        unset($this->ends[$task][$index]);

        return $ends[$index];
    }

    private function msBetween(string $start, string $end): int
    {
        return (int) CarbonImmutable::parse($start)->diffInMilliseconds(CarbonImmutable::parse($end));
    }

    /**
     * Null for any other record, or one that names no task or state.
     */
    private function scheduleRecord(MonologRecordDto $record): ?ScheduleRecordDto
    {
        $context = $this->monologRecordService->recordedContext($record, ScheduleRunRecorder::MESSAGE) ?? [];
        $task = $context['task'] ?? null;
        $state = is_string($context['state'] ?? null) ? RunStateEnum::tryFrom($context['state']) : null;

        if (! is_string($task) || ! $state instanceof RunStateEnum) {
            return null;
        }

        return new ScheduleRecordDto(
            task: $task,
            state: $state,
            at: $record->day.' '.$record->time,
            startedAt: is_string($context['startedAt'] ?? null) ? $context['startedAt'] : null,
            ms: is_int($context['ms'] ?? null) ? $context['ms'] : null,
            reason: is_string($context['reason'] ?? null) ? SkipReasonEnum::tryFrom($context['reason']) : null,
        );
    }
}
