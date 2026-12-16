<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

use DateTimeImmutable;
use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\DurationUnitEnum;
use Generator;

/**
 * Each line of nginx or Apache that starts as the combined format does is a record; any other line counts towards the request above it.
 *
 * @implements LogFormat<HandledRequestDto>
 */
final readonly class CombinedFormat implements LogFormat
{
    /** The fields up to the size, as combined, common, nginx's main and Apache's combinedio start a line, then whatever fields follow them. */
    private const string LINE = '~^\S+ \S+ \S+ \[(?<time>[^\]]+)\] "(?<method>[A-Za-z]+) (?<uri>\S+) HTTP/\d(?:\.\d)?" (?<status>\d{3}) (?<size>\d+|-)(?<rest>(?: .*)?)$~';

    private const string DURATION = '~ (?<duration>\d+(?:\.\d+)?)$~';

    /**
     * @param  DurationUnitEnum|null  $durationUnit  The unit of the last field of a line, which then is the time the server took; null when the lines hold no such time.
     */
    public function __construct(private ?DurationUnitEnum $durationUnit = null) {}

    public function day(string $line): ?string
    {
        return $this->handledRequest($line)?->day;
    }

    /**
     * Lines above the first handled request are skipped.
     */
    public function records(iterable $lines): Generator
    {
        $end = null;

        foreach ($lines as [$start, $lineEnd, $line]) {
            $end ??= $lineEnd;
            $handled = $this->handledRequest($line);

            if ($handled instanceof HandledRequestDto) {
                yield [$start, $end] => $handled;

                $end = null;
            }
        }
    }

    /**
     * A handled request dated in the timezone of the application from the offset its time carries; a size of - is none. A line whose request line is not a method, a path and a protocol, such as "-", is null.
     */
    private function handledRequest(string $line): ?HandledRequestDto
    {
        if (preg_match(self::LINE, $line, $match) !== 1) {
            return null;
        }

        $time = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $match['time']);

        if ($time === false) {
            return null;
        }

        $timestamp = $time->getTimestamp();

        return new HandledRequestDto(date('Y-m-d', $timestamp), date('H:i:s', $timestamp), strtoupper($match['method']), explode('?', $match['uri'])[0], (int) $match['status'], $this->duration($match['rest']), $match['size'] === '-' ? null : (int) $match['size']);
    }

    /**
     * The last of the fields after the size in seconds, when the source names its unit and it is a number.
     */
    private function duration(string $rest): ?float
    {
        if (! $this->durationUnit instanceof DurationUnitEnum || preg_match(self::DURATION, $rest, $match) !== 1) {
            return null;
        }

        return $this->durationUnit->seconds((float) $match['duration']);
    }
}
