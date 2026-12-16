<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Contracts\Logs;

use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Generator;

/**
 * The shape of the lines of a log source: the day a line tells, and the records its lines make up.
 *
 * @template-covariant TRecord of MonologRecordDto|ConsoleLineDto|HandledRequestDto = MonologRecordDto|ConsoleLineDto|HandledRequestDto
 */
interface LogFormat
{
    /**
     * The day a line was written on, or null for a line that tells none, such as the stack trace of a monolog record.
     */
    public function day(string $line): ?string;

    /**
     * Newest first, the records the lines make up, each keyed by the byte offsets its lines start and end at.
     *
     * @param  iterable<array{int, int, string}>  $lines  Newest first: the byte offsets a line starts and ends at, and the line.
     * @return Generator<array{int, int}, TRecord>
     */
    public function records(iterable $lines): Generator;
}
