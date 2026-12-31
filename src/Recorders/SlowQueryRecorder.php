<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Recorders;

use Fkrzski\LaravelMcpOps\Support\Locations;
use Fkrzski\LaravelMcpOps\Support\Logs\RecordLogger;
use Fkrzski\LaravelMcpOps\Support\Queries\SlowQueryConfig;
use Fkrzski\LaravelMcpOps\Support\Queries\SqlValues;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Throwable;

final class SlowQueryRecorder
{
    private bool $writing = false;

    /**
     * @param  string  $path  The file of its own the records go to without a channel.
     */
    public function __construct(
        private readonly SlowQueryConfig $config,
        private readonly QueryOrigins $origins,
        private readonly RecordLogger $recordLogger,
        private readonly Locations $locations,
        private readonly ExceptionHandler $exceptionHandler,
        private readonly string $path,
    ) {}

    public function listen(Dispatcher $events): void
    {
        $this->origins->listen($events);
        $events->listen(QueryExecuted::class, $this->record(...));
    }

    private function record(QueryExecuted $event): void
    {
        // A channel that writes with a query would otherwise record that query too, and again the one that records it.
        if ($this->writing || $event->time <= $this->config->thresholdMs) {
            return;
        }

        $this->writing = true;

        try {
            $this->recordLogger->to($this->config->channel, $this->path)->warning('Slow query', [
                'ms' => round($event->time, 2),
                'connection' => $event->connectionName,
                'sql' => SqlValues::hide($event),
                'location' => $this->location(),
                'origin' => $this->origins->current(),
            ]);
        } catch (Throwable $throwable) {
            $this->exceptionHandler->report($throwable);
        } finally {
            $this->writing = false;
        }
    }

    private function location(): ?string
    {
        $places = [];

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            // Its own frames lie in vendor/ too, unless a path repository links the package from elsewhere.
            if (isset($frame['file'], $frame['line']) && $frame['file'] !== __FILE__) {
                $places[] = $frame['file'].':'.$frame['line'];
            }
        }

        return $this->locations->first($places);
    }
}
