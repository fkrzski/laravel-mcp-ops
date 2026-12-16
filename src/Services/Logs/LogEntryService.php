<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Logs;

use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogEntryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogPageDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogQueryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\ReadStepEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogCursorException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Illuminate\Support\Str;
use Monolog\Level;

/**
 * Builds a page of masked entries of a log source for the log-entries MCP tool, newest first.
 */
final readonly class LogEntryService
{
    public function __construct(
        private LogReaderService $logReaderService,
        private LogRedactionService $logRedactionService,
        private MonologRecordService $monologRecordService,
        private LogLimits $limits,
    ) {}

    /**
     * @throws InvalidLogCursorException
     * @throws UnreadableLogException
     */
    public function page(LogQueryDto $query): LogPageDto
    {
        $entries = [];
        $characters = 0;

        $read = $this->logReaderService->read($query->source, $query->period, $query->cursor, function (MonologRecordDto|ConsoleLineDto $record) use ($query, &$entries, &$characters): ReadStepEnum {
            $entry = $this->entry($record, $query);

            if (! $entry instanceof LogEntryDto) {
                return ReadStepEnum::Continue;
            }

            if ($entries !== [] && $characters + strlen($entry->text) > $this->limits->pageCharacters) {
                return ReadStepEnum::StopBefore;
            }

            $entries[] = $entry;
            $characters += strlen($entry->text);

            return count($entries) === $query->limit ? ReadStepEnum::StopAfter : ReadStepEnum::Continue;
        });
        $limits = $this->limits;

        return new LogPageDto(
            meta: new LogMetaDto(
                ...$this->logRedactionService->maskMeta(),
                source: $read->source,
                from: $read->from,
                until: $read->until,
                oldestDay: $read->oldestDay,
            ),
            entries: $entries,
            nextCursor: $read->next?->token(),
            note: 'Newest entries first. A monolog entry keeps frame #0 and the frames outside vendor/ of each stack trace; the vendor frames between them are only counted. '
                .$this->monologRecordService->shorteningNote().' '
                .'The masks in meta are applied, and phrase is matched against this shortened, masked text. Pass nextCursor back as cursor for older entries; it is null once nothing older is left. '
                .sprintf('A page holds at most %d entries and about %s characters, and stops after reading %s of log, so with a rare level or phrase it can come back short or empty while nextCursor is still set: keep following it. ', $query->limit, number_format($limits->pageCharacters), $limits->scanBudget())
                .sprintf('A gzipped file of the log that inflates to more than %s is never read, so nextCursor is null at it too.', $limits->scanBudget()),
        );
    }

    /**
     * The record as an entry, or null when the level or the phrase leaves it out.
     */
    private function entry(MonologRecordDto|ConsoleLineDto $record, LogQueryDto $query): ?LogEntryDto
    {
        if ($record instanceof MonologRecordDto) {
            if ($query->minimumLevel instanceof Level && ! $query->minimumLevel->includes($record->level)) {
                return null;
            }

            $entry = $this->monologRecordService->shorten($record);
        } else {
            $entry = new LogEntryDto($record->day.' '.$record->time, null, $this->consoleText($record->text));
        }

        if ($query->phrase !== null && ! Str::contains($entry->text, $query->phrase, ignoreCase: true)) {
            return null;
        }

        return $entry;
    }

    private function consoleText(string $text): string
    {
        return Str::of($this->logRedactionService->redact($text))->replaceMatches('~\s*\.{4,}\s*~', ' … ')->trim()->limit($this->limits->lineCharacters, '…')->value();
    }
}
