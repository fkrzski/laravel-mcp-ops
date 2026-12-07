<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

/**
 * One line of a console log source as it was written, so it still needs masking before it leaves the application.
 */
final readonly class ConsoleLineDto
{
    /**
     * @param  string  $day  Y-m-d.
     * @param  string  $time  H:i:s.
     * @param  bool  $ownTime  False for a line that tells no time and takes the one of the line above it.
     */
    public function __construct(
        public string $day,
        public string $time,
        public string $text,
        public bool $ownTime,
    ) {}
}
