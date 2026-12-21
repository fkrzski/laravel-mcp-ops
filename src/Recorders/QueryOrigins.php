<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Recorders;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;

final class QueryOrigins
{
    /** @var list<array{object, string}> What runs now, each with its origin, the innermost last. */
    private array $running = [];

    /**
     * Each one ends on an event Laravel fires however it ended, so under Octane or in a queue worker nothing outlives its request or job.
     */
    public function listen(Dispatcher $events): void
    {
        $events->listen(RouteMatched::class, function (RouteMatched $event): void {
            $this->start($event->request, $event->request->getMethod().' '.$event->route->uri());
        });
        $events->listen(RequestHandled::class, function (RequestHandled $event): void {
            $this->finish($event->request);
        });
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->start($event->job, $event->job->resolveName());
        });
        $events->listen(JobAttempted::class, function (JobAttempted $event): void {
            $this->finish($event->job);
        });
        $events->listen(CommandStarting::class, function (CommandStarting $event): void {
            $this->start($event->input, 'artisan '.$event->command);
        });
        $events->listen(CommandFinished::class, function (CommandFinished $event): void {
            $this->finish($event->input);
        });
    }

    public function current(): ?string
    {
        return $this->running === [] ? null : array_last($this->running)[1];
    }

    private function start(object $runner, string $origin): void
    {
        $this->running[] = [$runner, $origin];
    }

    /**
     * What it started ends with it.
     */
    private function finish(object $runner): void
    {
        foreach ($this->running as $index => [$started]) {
            if ($started === $runner) {
                $this->running = array_slice($this->running, 0, $index);

                return;
            }
        }
    }
}
