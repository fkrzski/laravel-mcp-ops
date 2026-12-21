<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Recorders;

use Fkrzski\LaravelMcpOps\Support\Locations;
use Fkrzski\LaravelMcpOps\Support\Queries\SlowQueryConfig;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;
use Throwable;

final class SlowQueryRecorder
{
    /** A quoted string or a number standing alone, but never what sits in backticks or double quotes, which are names. */
    private const string VALUE = '~(?:`(?:[^`]++|``)*+`|"(?:[^"]++|"")*+")(*SKIP)(*FAIL)|\'(?:[^\'\\\\]++|\\\\.|\'\')*+(?:\'|\z)|(?<![\w.\x80-\xff])(?:0x[\da-f]++|\d++(?:\.\d*+)?(?:e[-+]?\d++)?|\.\d++)(?![\w\x80-\xff])~i';

    private bool $writing = false;

    /**
     * @param  string  $path  The file of its own the records go to without a channel.
     */
    public function __construct(
        private readonly SlowQueryConfig $config,
        private readonly QueryOrigins $origins,
        private readonly LogManager $logManager,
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
            $this->logger()->warning('Slow query', [
                'ms' => round($event->time, 2),
                'connection' => $event->connectionName,
                'sql' => preg_replace(self::VALUE, '?', $event->sql),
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

    private function logger(): LoggerInterface
    {
        /** @var Logger $logger */
        $logger = $this->config->channel === null
            ? $this->logManager->build(['driver' => 'daily', 'path' => $this->path, 'days' => 14])
            : $this->logManager->channel($this->config->channel);

        // Monolog itself, as a MessageLogged listener, such as the breadcrumbs of an error tracker, would send the query out.
        return $logger->getLogger();
    }
}
