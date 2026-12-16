<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Logs;

use Carbon\CarbonImmutable;
use Closure;
use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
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
use SplTempFileObject;

/**
 * Reads the records of a log source over a period back from the newest one, for every tool that reads logs.
 */
final readonly class LogReaderService
{
    public const int READ_BYTES = 1024 * 1024;

    public function __construct(private LogLimits $limits) {}

    /**
     * Hands the records of the period to onRecord newest first, read back from the cursor or from the end of the period, until onRecord stops the read.
     *
     * Reading also ends at the first record older than the period, at the end of the oldest file, once scan_bytes of log were read, or at a gzipped file that inflates to more than scan_bytes.
     * Each file is read back from the end of until, which a bisection finds, so the records newer than the period cost no scan_bytes.
     *
     * @template TFormat of LogFormatEnum
     *
     * @param  LogSource<TFormat>  $source
     * @param  Closure((TFormat is LogFormatEnum::Monolog ? MonologRecordDto : (TFormat is LogFormatEnum::Console ? ConsoleLineDto : (TFormat is LogFormatEnum::Caddy|LogFormatEnum::Combined ? HandledRequestDto : never)))): ReadStepEnum  $onRecord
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
     * The day of the first timestamp in the oldest file of the source, or in the first READ_BYTES of a gzipped one; null while it has none or cannot be inflated.
     *
     * @throws UnreadableLogException
     */
    private function oldestDay(LogSource $source): ?string
    {
        $file = $source->oldestFile() ?? throw UnreadableLogException::missing($source);
        [$handle] = $this->open($source, $file);

        // At a damaged gzip file fgets reads nothing forever on PHP 8.5 and throws on 8.6, where fread fails alike.
        if (str_ends_with($file, '.gz')) {
            $start = $handle->fread(self::READ_BYTES);

            if ($start === false) {
                return null;
            }

            $handle = new SplTempFileObject;
            $handle->fwrite($start);
        }

        return $this->datedLine($source->logFormat(), $handle, 0)['day'] ?? null;
    }

    /**
     * Newest first, the records of the days from until until, each keyed by the inode of its file and the byte offsets its lines start and end at.
     *
     * @template TFormat of LogFormatEnum
     *
     * @param  LogSource<TFormat>  $source
     * @param  CarbonImmutable  $from  The start of a day.
     * @param  CarbonImmutable  $until  The start of a day, read whole.
     * @return Generator<array{int, int, int}, (TFormat is LogFormatEnum::Monolog ? MonologRecordDto : (TFormat is LogFormatEnum::Console ? ConsoleLineDto : (TFormat is LogFormatEnum::Caddy|LogFormatEnum::Combined ? HandledRequestDto : never))), mixed, array{LogCursor|null, string|null}> It returns where to read on, if anywhere, and how far back it read once it stopped early, both null otherwise.
     *
     * @throws InvalidLogCursorException
     * @throws UnreadableLogException
     */
    private function records(LogSource $source, CarbonImmutable $from, CarbonImmutable $until, ?LogCursor $cursor): Generator
    {
        $format = $source->logFormat();
        $files = $source->periodFiles($from, $until);
        $first = $cursor instanceof LogCursor ? $this->cursorFile($source, $files, $cursor->inode) : 0;
        $before = $cursor?->before;
        $fromDay = $from->toDateString();
        $untilDay = $until->toDateString();
        $scanned = 0;
        $oldest = null;

        for ($index = $first, $count = count($files); $index < $count; $index++) {
            [$handle, $inode] = $this->open($source, $files[$index]);

            // Gzip cannot be read back from its end.
            if (str_ends_with($files[$index], '.gz')) {
                $handle = $this->inflated($source, $files[$index], $handle);

                if (! $handle instanceof SplTempFileObject) {
                    return [null, $oldest === null ? $untilDay.' 23:59:59' : $oldest->day.' '.$oldest->time];
                }
            }

            $size = $handle->fstat()['size'];

            // Copytruncate, which this does not follow, leaves the file shorter than where the cursor points.
            if ($before !== null && $before > $size) {
                throw new InvalidLogCursorException('The file the cursor points at is shorter than when the cursor was made. Start again without it.');
            }

            foreach ($format->records($this->lines($handle, $before ?? $this->periodEnd($format, $handle, $size, $untilDay))) as $offsets => $record) {
                [$start, $end] = $offsets;

                // Both kinds of file are chronological, so nothing older falls inside the period.
                if ($record->day < $fromDay) {
                    return [null, null];
                }

                $scanned += $end - $start;
                $oldest = $record;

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
     * The offset of the first line of the file dated after the day, or the size of the file when none is.
     */
    private function periodEnd(LogFormat $format, SplFileObject $handle, int $size, string $untilDay): int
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
    private function datedLine(LogFormat $format, SplFileObject $handle, int $offset): ?array
    {
        $handle->fseek(max($offset - 1, 0));

        // The line the offset falls inside, or the newline right before it.
        if ($offset > 0) {
            $handle->fgets();
        }

        while (! $handle->eof()) {
            $start = (int) $handle->ftell();
            $line = $handle->fgets();
            $day = $format->day($line);

            if ($day !== null) {
                return ['start' => $start, 'day' => $day];
            }
        }

        return null;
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
     * @return array{SplFileObject, int}
     *
     * @throws UnreadableLogException
     */
    private function open(LogSource $source, string $file): array
    {
        $path = $source->filePath($file);
        $handle = is_readable($path) ? new SplFileObject($path, 'rb') : throw UnreadableLogException::unreadable($source, $file);
        // A compress.zlib:// stream tells no inode.
        $inode = $handle->fstat()['ino'];

        if (! str_ends_with($file, '.gz')) {
            return [$handle, $inode];
        }

        if (! in_array('compress.zlib', stream_get_wrappers(), true)) {
            throw UnreadableLogException::withoutZlib($source, $file);
        }

        return [new SplFileObject('compress.zlib://'.$path, 'rb'), $inode];
    }

    private function inflated(LogSource $source, string $file, SplFileObject $gzipped): ?SplTempFileObject
    {
        $inflated = new SplTempFileObject;
        $size = 0;

        while (! $gzipped->eof()) {
            $block = $gzipped->fread(self::READ_BYTES);

            if ($block === false) {
                throw UnreadableLogException::damaged($source, $file);
            }

            $size += strlen($block);

            if ($size > $this->limits->scanBytes) {
                return null;
            }

            $inflated->fwrite($block);
        }

        return $inflated;
    }
}
