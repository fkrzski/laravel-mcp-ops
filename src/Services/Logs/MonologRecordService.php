<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Logs;

use Fkrzski\LaravelMcpOps\Dto\Logs\LogEntryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologExceptionDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Illuminate\Support\Str;
use Monolog\Level;

/**
 * The anatomy of a monolog record, for every tool that reads one: where a record starts, the exception it was logged with, and its text masked and cut short.
 */
final readonly class MonologRecordService
{
    private const string HEADER = '~^\[(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})[^\]]*\] [\w.-]+\.(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY): ~';

    /** The exception Laravel puts in the context of a record, with its stack trace and causes. */
    private const string EXCEPTION = '~"exception":"(\[object\] \(.*)~s';

    /** The class, the message up to the last " at file:line)", the file and the line, as monolog describes an exception. */
    private const string DESCRIPTION = '~^\[object\] \((\S+?)\(code: [^)]*\): (.*) at ([^\n]+):(\d+)\)~s';

    /** A frame names the file and line of its call, unless PHP made the call itself. */
    private const string FRAME = '~^#(?<index>\d+) (?<frame>(?:(?<file>.+?)\((?<line>\d+)\): )?.*)$~';

    /**
     * @param  string  $basePath  The application's directory, which locations are relative to.
     */
    public function __construct(
        private LogRedactionService $logRedactionService,
        private LogLimits $limits,
        private string $basePath,
    ) {}

    /**
     * The day, time and level of the record the line starts, or null for any other line, such as a frame of a stack trace.
     *
     * @return array{day: string, time: string, level: Level}|null
     */
    public function header(string $line): ?array
    {
        return str_starts_with($line, '[') && preg_match(self::HEADER, $line, $header) === 1
            ? ['day' => $header[1], 'time' => $header[2], 'level' => Level::fromName($header[3])]
            : null;
    }

    /**
     * The message the record was logged with, without its header and the context and extra data Laravel appends as JSON objects.
     */
    public function loggedMessage(MonologRecordDto $record): string
    {
        return Str::of(implode("\n", $record->lines))->replaceMatches(self::HEADER, '')->before(' {"')->value();
    }

    /**
     * The exception the record was logged with, or null without one or with one this cannot read; a cause it cannot read is left out.
     */
    public function exception(MonologRecordDto $record): ?MonologExceptionDto
    {
        if (preg_match(self::EXCEPTION, implode("\n", $record->lines), $context) !== 1) {
            return null;
        }

        $exceptions = explode("\n[previous exception] ", $context[1]);
        $causes = [];

        foreach (array_slice($exceptions, 1) as $cause) {
            $described = $this->described($cause, []);

            if ($described instanceof MonologExceptionDto) {
                $causes[] = $described;
            }
        }

        return $this->described($exceptions[0], $causes);
    }

    /**
     * The record as log-entries returns it: masked, with its lines and stack traces cut short.
     */
    public function shorten(MonologRecordDto $record): LogEntryDto
    {
        return new LogEntryDto($record->day.' '.$record->time, strtolower($record->level->getName()), $this->shortened($record->lines));
    }

    /**
     * An exception as PHP writes it, such as the one Horizon keeps for a failed job, masked and cut short as the text of a record.
     */
    public function shortenException(string $exception): string
    {
        return $this->shortened(explode("\n", $exception));
    }

    /**
     * The limits shorten() cuts at, as the notes of the tools tell them.
     */
    public function shorteningNote(): string
    {
        return sprintf('A line is cut at %s characters, a stack frame at %s and an entry at %s.', number_format($this->limits->lineCharacters), number_format($this->limits->frameCharacters), number_format($this->limits->entryCharacters));
    }

    /**
     * @param  string  $exception  One exception of the context, from its description to the end of its stack trace.
     * @param  list<MonologExceptionDto>  $causes
     */
    private function described(string $exception, array $causes): ?MonologExceptionDto
    {
        if (preg_match(self::DESCRIPTION, Str::before($exception, "\n[stacktrace]\n"), $thrown) !== 1) {
            return null;
        }

        $thrownAt = $this->path($thrown[3]).':'.$thrown[4];
        $frames = [];

        foreach (explode("\n", Str::after($exception, "\n[stacktrace]\n")) as $line) {
            if (preg_match(self::FRAME, $line, $frame, PREG_UNMATCHED_AS_NULL) === 1 && $frame['file'] !== null) {
                $frames[] = $this->path($frame['file']).':'.$frame['line'];
            }
        }

        return new MonologExceptionDto(
            class: $this->unescape($thrown[1]),
            message: $this->unescape($thrown[2]),
            thrownAt: $thrownAt,
            frames: $frames,
            location: $this->location([$thrownAt, ...$frames]),
            causes: $causes,
        );
    }

    /**
     * @param  list<string>  $places  The file:line it was thrown at, then those of its stack frames.
     */
    private function location(array $places): ?string
    {
        $basePath = strtr($this->basePath, '\\', '/').'/';

        foreach ($places as $place) {
            $place = str_starts_with($place, $basePath) ? substr($place, strlen($basePath)) : $place;

            if (! $this->isOutsideApplication(Str::beforeLast($place, ':'))) {
                return $place;
            }
        }

        return null;
    }

    /**
     * A Windows path comes escaped like the rest of the JSON, and reads like any other once its backslashes are slashes.
     */
    private function path(string $file): string
    {
        return strtr($this->unescape($file), '\\', '/');
    }

    /**
     * Monolog writes the exception as a JSON string, so its backslashes and quotes come escaped.
     */
    private function unescape(string $text): string
    {
        return strtr($text, ['\\\\' => '\\', '\\"' => '"']);
    }

    /**
     * @param  list<string>  $lines
     */
    private function shortened(array $lines): string
    {
        $lines = explode("\n", $this->logRedactionService->redact(implode("\n", $lines)));
        $kept = [];
        $skippedFrames = 0;

        foreach ($lines as $line) {
            if (preg_match(self::FRAME, $line, $frame) === 1) {
                if ($frame['frame'] === '{main}') {
                    continue;
                }

                if ($frame['index'] !== '0' && $this->isVendorFrame($frame['frame'])) {
                    $skippedFrames++;

                    continue;
                }

                $line = Str::limit($this->logRedactionService->redactFrame($line), $this->limits->frameCharacters, '…');
            } elseif (trim($line) === '') {
                continue;
            } else {
                $line = Str::limit($line, $this->limits->lineCharacters, '…');
            }

            if ($skippedFrames > 0) {
                $kept[] = $this->skippedFramesLine($skippedFrames);
                $skippedFrames = 0;
            }

            $kept[] = $line;
        }

        if ($skippedFrames > 0) {
            $kept[] = $this->skippedFramesLine($skippedFrames);
        }

        return Str::limit(implode("\n", $kept), $this->limits->entryCharacters, '…');
    }

    private function skippedFramesLine(int $frames): string
    {
        return "… {$frames} ".Str::plural('vendor frame', $frames);
    }

    /**
     * Shortening leaves out the frames of vendor/, also in a Windows path, and the calls PHP made itself.
     */
    private function isVendorFrame(string $frame): bool
    {
        return str_contains(strtr($frame, '\\', '/'), '/vendor/') || str_starts_with($frame, '[internal function]');
    }

    /**
     * A location also passes over the entry files, which every error passes through and would glue unrelated ones together.
     *
     * @param  string  $file  Relative to the application when it lies inside it.
     */
    private function isOutsideApplication(string $file): bool
    {
        return str_contains('/'.$file, '/vendor/') || $file === 'artisan' || str_starts_with($file, 'public/');
    }
}
