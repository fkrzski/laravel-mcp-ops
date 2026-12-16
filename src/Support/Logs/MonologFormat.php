<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Generator;
use Monolog\Level;

/**
 * A record starts at a header that tells its time and level, and takes the lines below it, such as its stack trace.
 *
 * @implements LogFormat<MonologRecordDto>
 */
final readonly class MonologFormat implements LogFormat
{
    public const string HEADER = '~^\[(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})[^\]]*\] [\w.-]+\.(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY): ~';

    public function day(string $line): ?string
    {
        return $this->header($line)['day'] ?? null;
    }

    /**
     * Lines above the first header belong to no record and are skipped.
     */
    public function records(iterable $lines): Generator
    {
        $recordLines = [];
        $end = null;

        foreach ($lines as [$start, $lineEnd, $line]) {
            $end ??= $lineEnd;
            $recordLines[] = $line;

            $header = $this->header($line);

            if ($header !== null) {
                yield [$start, $end] => new MonologRecordDto($header['day'], $header['time'], $header['level'], array_reverse($recordLines));

                $recordLines = [];
                $end = null;
            }
        }
    }

    /**
     * @return array{day: string, time: string, level: Level}|null
     */
    private function header(string $line): ?array
    {
        return str_starts_with($line, '[') && preg_match(self::HEADER, $line, $header) === 1
            ? ['day' => $header[1], 'time' => $header[2], 'level' => Level::fromName($header[3])]
            : null;
    }
}
