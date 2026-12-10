<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Logs;

use Carbon\CarbonImmutable;
use Closure;
use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogReadDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\ReadStepEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogCursorException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogCursor;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Generator;
use SplFileObject;

/**
 * Reads the records of a log source over a period back from the newest one, for every tool that reads logs.
 */
final readonly class LogReaderService
{
    public const int READ_BYTES = 1024 * 1024;

    private const string CONSOLE_TIME = '~^\s*(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})\s~';

    /** The access logger of Caddy, or one of the loggers a log directive names under it, such as http.log.access.log0. */
    private const string ACCESS_LOGGER = '~^http\.log\.access(?:\.|$)~';

    public function __construct(
        private LogLimits $limits,
        private MonologRecordService $monologRecordService,
    ) {}

    /**
     * Hands the records of the period to onRecord newest first, read back from the cursor or from the end of the period, until onRecord stops the read.
     *
     * Reading also ends at the first record older than the period, at the end of the oldest file, or once scan_bytes of log were read.
     * Each file is read back from the end of until, which a bisection finds, so the records newer than the period cost no scan_bytes.
     *
     * @template TFormat of LogFormatEnum
     *
     * @param  LogSource<TFormat>  $source
     * @param  Closure((TFormat is LogFormatEnum::Monolog ? MonologRecordDto : (TFormat is LogFormatEnum::Console ? ConsoleLineDto : (TFormat is LogFormatEnum::Access ? HandledRequestDto : never)))): ReadStepEnum  $onRecord
     *
     * @throws InvalidLogCursorException
     * @throws UnreadableLogException
     */
    public function read(LogSource $source, LogPeriod $period, ?LogCursor $cursor, Closure $onRecord): LogReadDto
    {
        $oldestDay = $this->oldestDay($source);
        $until = $period->until;
        $from = $period->from ?? ($oldestDay === null ? $until : CarbonImmutable::parse($oldestDay));
        $records = $this->records($source, $from, $until, $cursor);
        $stoppedAt = null;

        foreach ($records as $position => $record) {
            [$inode, $start, $end] = $position;
            $step = $onRecord($record);

            if ($step !== ReadStepEnum::Continue) {
                $stoppedAt = new LogCursor($inode, $step === ReadStepEnum::StopBefore ? $end : $start);

                break;
            }
        }

        // A read that onRecord stopped never ran out of scan_bytes.
        [$next, $readBackTo] = $stoppedAt instanceof LogCursor ? [$stoppedAt, null] : $records->getReturn();

        return new LogReadDto($source->name, $from->toDateString(), $until->toDateString(), $oldestDay, $readBackTo !== null, $readBackTo, $next);
    }

    /**
     * The day of the first timestamp in the oldest file of the source, or null while that file has none.
     *
     * @throws UnreadableLogException
     */
    private function oldestDay(LogSource $source): ?string
    {
        $handle = $this->open($source, $source->oldestFile() ?? throw UnreadableLogException::missing($source));

        return $this->datedLine($source->format, $handle, 0)['day'] ?? null;
    }

    /**
     * Newest first, the records of the days from until until, each keyed by the inode of its file and the byte offsets its lines start and end at.
     *
     * @template TFormat of LogFormatEnum
     *
     * @param  LogSource<TFormat>  $source
     * @param  CarbonImmutable  $from  The start of a day.
     * @param  CarbonImmutable  $until  The start of a day, read whole.
     * @return Generator<array{int, int, int}, (TFormat is LogFormatEnum::Monolog ? MonologRecordDto : (TFormat is LogFormatEnum::Console ? ConsoleLineDto : (TFormat is LogFormatEnum::Access ? HandledRequestDto : never))), mixed, array{LogCursor|null, string|null}> It returns where to read on and the time of the oldest record read once scan_bytes ran out, both null otherwise.
     *
     * @throws InvalidLogCursorException
     * @throws UnreadableLogException
     */
    private function records(LogSource $source, CarbonImmutable $from, CarbonImmutable $until, ?LogCursor $cursor): Generator
    {
        $files = array_values(array_filter($source->fileNames($from, $until), static fn (string $file): bool => is_file($source->filePath($file))));
        $first = $cursor instanceof LogCursor ? $this->cursorFile($source, $files, $cursor->inode) : 0;
        $before = $cursor?->before;
        $fromDay = $from->toDateString();
        $untilDay = $until->toDateString();
        $scanned = 0;

        for ($index = $first, $count = count($files); $index < $count; $index++) {
            $handle = $this->open($source, $files[$index]);
            ['ino' => $inode, 'size' => $size] = $handle->fstat();

            // Copytruncate, which this does not follow, leaves the file shorter than where the cursor points.
            if ($before !== null && $before > $size) {
                throw new InvalidLogCursorException('The file the cursor points at is shorter than when the cursor was made. Start again without it.');
            }

            foreach ($this->fileRecords($source->format, $handle, $before ?? $this->periodEnd($source->format, $handle, $size, $untilDay)) as $offsets => $record) {
                [$start, $end] = $offsets;

                // Both kinds of file are chronological, so nothing older falls inside the period.
                if ($record->day < $fromDay) {
                    return [null, null];
                }

                $scanned += $end - $start;

                if ($record->day <= $untilDay) {
                    yield [$inode, $start, $end] => $record;
                }

                if ($scanned >= $this->limits->scanBytes) {
                    return [new LogCursor($inode, $start), $record->day.' '.$record->time];
                }
            }

            $before = null;
        }

        return [null, null];
    }

    /**
     * The index of the file the cursor points at among the files of the period, found by its inode, so a file renamed by a rotation since is still found.
     *
     * @param  list<string>  $files
     *
     * @throws InvalidLogCursorException
     */
    private function cursorFile(LogSource $source, array $files, int $inode): int
    {
        foreach ($files as $index => $file) {
            if (fileinode($source->filePath($file)) === $inode) {
                return $index;
            }
        }

        throw new InvalidLogCursorException('The cursor points at a file outside this source and these days, or one rotated away since. Start again without it.');
    }

    /**
     * @return Generator<array{int, int}, MonologRecordDto|ConsoleLineDto|HandledRequestDto>
     */
    private function fileRecords(LogFormatEnum $format, SplFileObject $handle, int $before): Generator
    {
        return match ($format) {
            LogFormatEnum::Monolog => $this->monologRecords($handle, $before),
            LogFormatEnum::Console => $this->consoleLines($handle, $before),
            LogFormatEnum::Access => $this->handledRequests($handle, $before),
        };
    }

    /**
     * The offset of the first line of the file dated after the day, or the size of the file when none is.
     */
    private function periodEnd(LogFormatEnum $format, SplFileObject $handle, int $size, string $untilDay): int
    {
        $low = 0;
        $high = $size;

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $line = $this->datedLine($format, $handle, $middle);

            if ($line === null || $line['day'] > $untilDay) {
                $high = $middle;
            } else {
                // No dated line starts right after the first offset that finds the later line, so a step a byte past it finds the same line.
                $low = $middle + 1; // @pest-mutate-ignore: IncrementInteger
            }
        }

        return $this->datedLine($format, $handle, $low)['start'] ?? $size;
    }

    /**
     * The first line that tells its day and starts at the offset or after it.
     *
     * @return array{start: int, day: string}|null
     */
    private function datedLine(LogFormatEnum $format, SplFileObject $handle, int $offset): ?array
    {
        $handle->fseek(max($offset - 1, 0));

        // The line the offset falls inside, or the newline right before it.
        if ($offset > 0) {
            $handle->fgets();
        }

        while (! $handle->eof()) {
            $start = (int) $handle->ftell();
            $day = $this->day($format, $handle->fgets());

            if ($day !== null) {
                return ['start' => $start, 'day' => $day];
            }
        }

        return null;
    }

    /**
     * The day a line was written on, or null for a line that tells none, such as the stack trace of a monolog record.
     */
    private function day(LogFormatEnum $format, string $line): ?string
    {
        return match ($format) {
            LogFormatEnum::Monolog => $this->monologRecordService->header($line)['day'] ?? null,
            LogFormatEnum::Console => preg_match(self::CONSOLE_TIME, $line, $time) === 1 ? $time[1] : null,
            LogFormatEnum::Access => $this->handledRequest($line)?->day,
        };
    }

    /**
     * Newest first; lines above the file's first header belong to no record and are skipped.
     *
     * @return Generator<array{int, int}, MonologRecordDto>
     */
    private function monologRecords(SplFileObject $handle, int $before): Generator
    {
        $lines = [];
        $end = null;

        foreach ($this->lines($handle, $before) as [$start, $lineEnd, $line]) {
            $end ??= $lineEnd;
            $lines[] = $line;

            $header = $this->monologRecordService->header($line);

            if ($header !== null) {
                yield [$start, $end] => new MonologRecordDto($header['day'], $header['time'], $header['level'], array_reverse($lines));

                $lines = [];
                $end = null;
            }
        }
    }

    /**
     * Newest first. A line without a timestamp takes the one of the line before it, so it waits until that line is read; lines above the file's first timestamp are skipped.
     *
     * @return Generator<array{int, int}, ConsoleLineDto>
     */
    private function consoleLines(SplFileObject $handle, int $before): Generator
    {
        $waiting = [];

        foreach ($this->lines($handle, $before) as [$start, $end, $text]) {
            if (trim($text) === '') {
                continue;
            }

            if (preg_match(self::CONSOLE_TIME, $text, $time) !== 1) {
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

    /**
     * Newest first. The other lines of the server count towards the request above them, as the lines of a monolog record do; lines above the file's first request are skipped.
     *
     * @return Generator<array{int, int}, HandledRequestDto>
     */
    private function handledRequests(SplFileObject $handle, int $before): Generator
    {
        $end = null;

        foreach ($this->lines($handle, $before) as [$start, $lineEnd, $line]) {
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

        if (! is_string($logger) || preg_match(self::ACCESS_LOGGER, $logger) !== 1 || ! is_numeric($ts) || ! is_string($method) || ! is_string($uri) || ! is_int($status) || ! is_numeric($duration)) {
            return null;
        }

        return new HandledRequestDto(date('Y-m-d', (int) $ts), date('H:i:s', (int) $ts), strtoupper($method), explode('?', $uri)[0], $status, (float) $duration, is_int($size) ? $size : null);
    }

    /**
     * Newest first, read back from `$before`, so a read costs what it returns rather than the whole file.
     *
     * @return Generator<int, array{int, int, string}> The byte offsets a line starts and ends at, and the line.
     */
    private function lines(SplFileObject $handle, int $before): Generator
    {
        $position = $before;
        $lineEnd = $position;
        $unread = '';

        while ($position > 0) {
            $read = min(self::READ_BYTES, $position);
            $position -= $read;
            $handle->fseek($position);
            $unread = $this->block($handle, $read).$unread;
            $cut = strlen($unread);

            // A newline before the last byte of the line ends the line above it, so the line after that newline is whole.
            while ($cut !== 1 && ($newline = strrpos($unread, "\n", $cut - 2 - strlen($unread))) !== false) {
                yield [$position + $newline + 1, $lineEnd, rtrim(substr($unread, $newline + 1, $cut - $newline - 1), "\r\n")];

                $lineEnd = $position + $newline + 1;
                $cut = $newline + 1;
            }

            $unread = substr($unread, 0, $cut);
        }

        // Empty when the read starts at the start of the file, which no format takes for a record.
        yield [0, $lineEnd, rtrim($unread, "\r\n")];
    }

    /**
     * The next length bytes of the file, in as many reads as it takes: a stream other than a plain file, such as one a stream wrapper serves, hands over 8 KB a read.
     */
    private function block(SplFileObject $handle, int $length): string
    {
        $block = '';

        while (strlen($block) < $length) {
            $filled = strlen($block);
            $block .= $handle->fread($length - $filled);

            if (strlen($block) === $filled) {
                throw UnreadableLogException::shortened($handle->getFilename());
            }
        }

        return $block;
    }

    /**
     * @throws UnreadableLogException
     */
    private function open(LogSource $source, string $file): SplFileObject
    {
        $path = $source->filePath($file);

        return is_readable($path) ? new SplFileObject($path, 'rb') : throw UnreadableLogException::unreadable($source, $file);
    }
}
