<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Contracts\Logs;

use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Generator;

/**
 * The shape of the lines of a log source: the time a line tells, and the records its lines make up.
 *
 * @template-covariant TRecord of MonologRecordDto|ConsoleLineDto|HandledRequestDto = MonologRecordDto|ConsoleLineDto|HandledRequestDto
 */
interface LogFormat
{
    /**
     * Y-m-d H:i:s in the timezone of the application; null for a line that tells none.
     */
    public function time(string $line): ?string;

    /**
     * Newest first, the records the lines make up, each keyed by the byte offsets its lines start and end at.
     *
     * @param  iterable<array{int, int, string}>  $lines  Newest first: the byte offsets a line starts and ends at, and the line.
     * @return Generator<array{int, int}, TRecord>
     */
    public function records(iterable $lines): Generator;
}
