<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Logs;

use Fkrzski\LaravelMcpOps\Dto\Logs\LogEntryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologExceptionDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Support\Locations;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\MonologFormat;
use Illuminate\Support\Str;

final readonly class MonologRecordService
{
    /** The exception Laravel puts in the context of a record, with its stack trace and causes. */
    private const string EXCEPTION = '~"exception":"(\[object\] \(.*)~s';

    /** The class, the message up to the last " at file:line)", the file and the line, as monolog describes an exception. */
    private const string DESCRIPTION = '~^\[object\] \((\S+?)\(code: [^)]*\): (.*) at ([^\n]+):(\d+)\)~s';

    /** The class, the message up to the last " in file:line", the file and the line, as PHP prints an exception; one without a message has no colon. */
    private const string PRINTED = '~^(\S+?)(?:: (.*))? in ([^\n]+):(\d+)$~sD';

    /** What PHP prints between a cause and the exception it led to. */
    private const string PRINTED_NEXT = "{main}\n\nNext ";

    private const string PRINTED_TRACE = "\nStack trace:\n";

    /** A frame names the file and line of its call, unless PHP made the call itself. */
    private const string FRAME = '~^#(?<index>\d+) (?<frame>(?:(?<file>.+?)\((?<line>\d+)\): )?.*)$~';

    /** The first JSON object, as the extra of a record can follow its context. */
    private const string CONTEXT = '~^(?<object>\{(?:[^{}"]++|"(?:[^"\\\\]++|\\\\.)*+"|(?&object))*+\})~';

    /**
     * @param  string  $basePath  The application's directory, which locations are relative to.
     */
    public function __construct(
        private LogRedactionService $logRedactionService,
        private LogLimits $limits,
        private string $basePath,
    ) {}

    public function loggedMessage(MonologRecordDto $record): string
    {
        return Str::of(implode("\n", $record->lines))->replaceMatches(MonologFormat::HEADER, '')->before(' {"')->value();
    }

    /**
     * The context of a record a recorder wrote with this message; null for any other record.
     *
     * @return array<array-key, mixed>|null
     */
    public function recordedContext(MonologRecordDto $record, string $message): ?array
    {
        if ($this->loggedMessage($record) !== $message) {
            return null;
        }

        // Laravel's formatter writes the escaped line breaks of a context as they are, so the SQL of a query written over several lines spans as many.
        $context = str_replace("\n", '\n', Str::after(implode("\n", $record->lines), $message.' '));

        if (preg_match(self::CONTEXT, $context, $match) !== 1) {
            return null;
        }

        $context = json_decode($match['object'], true);

        return is_array($context) ? $context : null;
    }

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
     * The exception thrown last of one PHP printed, as a store of failed jobs holds it: PHP prints its causes before it, and they are left out.
     */
    public function printedException(string $text): ?MonologExceptionDto
    {
        $exception = Str::afterLast($text, self::PRINTED_NEXT);

        if (preg_match(self::PRINTED, Str::beforeLast($exception, self::PRINTED_TRACE), $thrown) !== 1) {
            return null;
        }

        $thrownAt = $this->path($thrown[3]).':'.$thrown[4];
        $frames = $this->frames(Str::afterLast($exception, self::PRINTED_TRACE));

        return new MonologExceptionDto(
            class: $thrown[1],
            message: $thrown[2],
            thrownAt: $thrownAt,
            frames: $frames,
            location: $this->location($thrownAt, $frames),
            causes: [],
        );
    }

    public function shorten(MonologRecordDto $record): LogEntryDto
    {
        return new LogEntryDto($record->day.' '.$record->time, strtolower($record->level->getName()), $this->shortened($record->lines));
    }

    public function shortenException(string $exception): string
    {
        return $this->shortened(explode("\n", $exception));
    }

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
        $frames = $this->frames(Str::after($exception, "\n[stacktrace]\n"));

        return new MonologExceptionDto(
            class: $this->unescape($thrown[1]),
            message: $this->unescape($thrown[2]),
            thrownAt: $thrownAt,
            frames: $frames,
            location: $this->location($thrownAt, $frames),
            causes: $causes,
        );
    }

    /**
     * The file:line of each frame of a stack trace that names one.
     *
     * @return list<string>
     */
    private function frames(string $trace): array
    {
        $frames = [];

        foreach (explode("\n", $trace) as $line) {
            if (preg_match(self::FRAME, $line, $frame, PREG_UNMATCHED_AS_NULL) === 1 && $frame['file'] !== null) {
                $frames[] = $this->path($frame['file']).':'.$frame['line'];
            }
        }

        return $frames;
    }

    /**
     * @param  list<string>  $frames
     */
    private function location(string $thrownAt, array $frames): ?string
    {
        return new Locations($this->basePath)->first([$thrownAt, ...$frames]);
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

    private function isVendorFrame(string $frame): bool
    {
        return str_contains(strtr($frame, '\\', '/'), '/vendor/') || str_starts_with($frame, '[internal function]');
    }
}
