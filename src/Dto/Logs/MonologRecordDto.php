<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

use Monolog\Level;

/**
 * One record of a monolog log source as it was written, so its lines still need masking before they leave the application.
 */
final readonly class MonologRecordDto
{
    /**
     * @param  string  $day  Y-m-d.
     * @param  string  $time  H:i:s.
     * @param  list<string>  $lines  In the order they were written.
     */
    public function __construct(
        public string $day,
        public string $time,
        public Level $level,
        public array $lines,
    ) {}
}
