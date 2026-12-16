<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Generator;

/**
 * Each line is a record, dated by the time it starts with or, without one, by the line above it.
 *
 * @implements LogFormat<ConsoleLineDto>
 */
final readonly class ConsoleFormat implements LogFormat
{
    private const string TIME = '~^\s*(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})\s~';

    public function day(string $line): ?string
    {
        return preg_match(self::TIME, $line, $time) === 1 ? $time[1] : null;
    }

    /**
     * A line without a time waits until the line above it is read; empty lines and lines above the first time are skipped.
     */
    public function records(iterable $lines): Generator
    {
        $waiting = [];

        foreach ($lines as [$start, $end, $text]) {
            if (trim($text) === '') {
                continue;
            }

            if (preg_match(self::TIME, $text, $time) !== 1) {
                $waiting[] = [$start, $end, $text];

                continue;
            }

            foreach ($waiting as [$waitingStart, $waitingEnd, $waitingText]) {
                yield [$waitingStart, $waitingEnd] => new ConsoleLineDto($time[1], $time[2], $waitingText, ownTime: false);
            }

            yield [$start, $end] => new ConsoleLineDto($time[1], $time[2], $text, ownTime: true);

            $waiting = [];
        }
    }
}
