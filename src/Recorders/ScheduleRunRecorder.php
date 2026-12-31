<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Recorders;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Enums\Schedule\RunStateEnum;
use Fkrzski\LaravelMcpOps\Enums\Schedule\SkipReasonEnum;
use Fkrzski\LaravelMcpOps\Support\Logs\RecordLogger;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\Support\Schedule\TaskName;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;
use WeakMap;

final class ScheduleRunRecorder
{
    public const string MESSAGE = 'Scheduled task';

    /** @var WeakMap<Event, CarbonImmutable> When each run without an end yet started. */
    private WeakMap $starts;

    /**
     * @param  string  $basePath  The application's directory, which the names of the tasks leave out.
     * @param  string  $path  The file of its own the records go to without a channel.
     */
    public function __construct(
        private readonly ScheduleConfig $config,
        private readonly RecordLogger $recordLogger,
        private readonly ExceptionHandler $exceptionHandler,
        private readonly string $basePath,
        private readonly string $path,
    ) {
        $this->starts = new WeakMap;
    }

    public function listen(Dispatcher $events): void
    {
        $events->listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event): void {
            $this->start($event->task);
        });
        $events->listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            // It fires before ScheduledTaskFailed for a command that failed, and for a task in background as soon as that was launched.
            if ($this->isTurnedAway($event->task) || ! $event->task->runInBackground && (int) $event->task->exitCode === 0) {
                $this->end($event->task, RunStateEnum::Done);
            }
        });
        $events->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            $this->end($event->task, RunStateEnum::Failed);
        });
        $events->listen(ScheduledBackgroundTaskFinished::class, function (ScheduledBackgroundTaskFinished $event): void {
            // schedule:finish runs in a process of its own, which never saw the start.
            $this->write($event->task, $event->task->exitCode === 0 ? RunStateEnum::Done : RunStateEnum::Failed, ['startedAt' => null, 'ms' => null]);
        });
        $events->listen(ScheduledTaskSkipped::class, function (ScheduledTaskSkipped $event): void {
            // Laravel tells no reason before 13.41.
            $this->write($event->task, RunStateEnum::Skipped, ['reason' => ($event->reason ?? null)?->value]);
        });
    }

    private function start(Event $task): void
    {
        $this->starts[$task] = CarbonImmutable::now();
        $this->write($task, RunStateEnum::Started);
    }

    /**
     * Laravel can fire a second end for one run: a run turned away keeps the exit code and the exception of the run before it.
     */
    private function end(Event $task, RunStateEnum $state): void
    {
        $startedAt = $this->starts[$task] ?? null;

        if (! $startedAt instanceof CarbonImmutable) {
            return;
        }

        unset($this->starts[$task]);
        $context = ['startedAt' => $startedAt->format('Y-m-d H:i:s')];

        if ($this->isTurnedAway($task)) {
            $this->write($task, RunStateEnum::Skipped, [...$context, 'reason' => SkipReasonEnum::Overlapping->value]);
        } else {
            $this->write($task, $state, [...$context, 'ms' => (int) round($startedAt->diffInMilliseconds())]);
        }
    }

    /**
     * Whether another process took the lock of withoutOverlapping() after the task had passed its filters, which Laravel tells since 13.13.
     */
    private function isTurnedAway(Event $task): bool
    {
        return (get_object_vars($task)['skippedBecauseOverlapping'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(Event $task, RunStateEnum $state, array $context = []): void
    {
        try {
            $this->recordLogger->to($this->config->channel, $this->path)->info(self::MESSAGE, [
                'task' => TaskName::of($task, $this->basePath),
                'state' => $state->value,
                ...$context,
            ]);
        } catch (Throwable $throwable) {
            $this->exceptionHandler->report($throwable);
        }
    }
}
