<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Generator;

/**
 * Each handled request of Caddy's JSON access log is a record; the other lines of the server count towards the request above them.
 *
 * @implements LogFormat<HandledRequestDto>
 */
final readonly class AccessFormat implements LogFormat
{
    /** The access logger of Caddy, or one of the loggers a log directive names under it, such as http.log.access.log0. */
    private const string LOGGER = '~^http\.log\.access(?:\.|$)~';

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
     * A handled request as Caddy's JSON encoder writes it by default, with ts and duration in seconds and size in bytes, dated in the timezone of the application.
     * A line without a whole number of bytes in size is still a request, one with no size. Any other line, such as a message of the server or of another of its loggers, is null.
     */
    private function handledRequest(string $line): ?HandledRequestDto
    {
        $entry = json_decode($line, associative: true);

        if (! is_array($entry) || ($entry['msg'] ?? null) !== 'handled request') {
            return null;
        }

        $logger = $entry['logger'] ?? null;
        $ts = $entry['ts'] ?? null;
        $method = data_get($entry, 'request.method');
        $uri = data_get($entry, 'request.uri');
        $status = $entry['status'] ?? null;
        $duration = $entry['duration'] ?? null;
        $size = $entry['size'] ?? null;

        if (! is_string($logger) || preg_match(self::LOGGER, $logger) !== 1 || ! is_numeric($ts) || ! is_string($method) || ! is_string($uri) || ! is_int($status) || ! is_numeric($duration)) {
            return null;
        }

        return new HandledRequestDto(date('Y-m-d', (int) $ts), date('H:i:s', (int) $ts), strtoupper($method), explode('?', $uri)[0], $status, (float) $duration, is_int($size) ? $size : null);
    }
}
