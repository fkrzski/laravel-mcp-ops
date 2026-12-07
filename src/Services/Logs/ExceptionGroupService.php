<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Logs;

use Fkrzski\LaravelMcpOps\Dto\Logs\ExceptionGroupDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\ExceptionGroupsDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\ExceptionQueryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogPeriodMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologExceptionDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\ExceptionSortEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\ReadStepEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Illuminate\Support\Str;

/**
 * Groups the entries of a log source over a period into errors, as an error tracker groups its issues, for the exceptions MCP tool.
 */
final readonly class ExceptionGroupService
{
    /** @var array<string, string> */
    private const array MARKERS = [
        '~\b[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}\b~i' => '[uuid]',
        // A digit and a letter, so neither a number nor a word.
        '~\b(?=[a-f]*\d)(?=\d*[a-f])[\da-f]{8,}\b~i' => '[hex]',
        // Whole, so v2 or 42S22 keep their digits.
        '~(?<!\w)\d+(?:\.\d+)*+(?!\w)~' => '[number]',
    ];

    /** Filled with the characters of a message, the characters of the samples and the MB counting reads at most; one literal, so no sentence of it can go missing. */
    private const string NOTE = "Errors of the period, at the level asked for and above. An entry logged with an exception is grouped by its class and its location: the first place outside vendor/ and the entry files (artisan, public/), looking at where it was thrown and then at its stack frames. An exception with no such place is grouped by its class and message, an entry without an exception by its message. Its causes ([previous exception]) only show in the sample. message is the one of the newest entry, masked, cut at %s characters, with numbers, UUIDs and hex strings replaced by [number], [uuid] and [hex]; location and the paths in message are relative to the application. perDay counts by the days of the log's own timestamps; for a period of one day (from = until) perHour counts by their hours, and for a longer one it is null. sample is the newest entry as log-entries returns it; once the samples hold about %s characters, the next ones are null, so read them with log-entries. Counting reads the whole period but stops after %s of log: then meta.incomplete is true and the numbers leave out everything older than meta.readBackTo, so ask for fewer days.";

    /**
     * @param  string  $basePath  The application's directory, which paths in messages are relative to.
     */
    public function __construct(
        private LogReaderService $logReaderService,
        private MonologRecordService $monologRecordService,
        private LogRedactionService $logRedactionService,
        private LogLimits $limits,
        private string $basePath,
    ) {}

    /**
     * @throws UnreadableLogException
     */
    public function groups(ExceptionQueryDto $query): ExceptionGroupsDto
    {
        /** @var array<string, array{class: string|null, message: string, location: string|null, count: int, perDay: array<string, int>, perHour: array<string, int>, firstSeen: string, newest: MonologRecordDto}> $groups */
        $groups = [];

        $read = $this->logReaderService->read($query->source, $query->period, null, function (MonologRecordDto $record) use ($query, &$groups): ReadStepEnum {
            if (! $query->minimumLevel->includes($record->level)) {
                return ReadStepEnum::Continue;
            }

            [$class, $message, $location] = $this->describe($record);
            // A location never equals a message, whose numbers are already markers.
            $key = implode("\0", [$class, $location ?? $this->summary($message)]);
            $time = $record->day.' '.$record->time;
            // Keyed by the hour alone, so a longer period, whose perHour is dropped, still holds at most 24.
            $hour = substr($record->time, 0, 2);

            if (isset($groups[$key])) {
                $groups[$key]['count']++;
                $groups[$key]['perDay'][$record->day] = ($groups[$key]['perDay'][$record->day] ?? 0) + 1;
                $groups[$key]['perHour'][$hour] = ($groups[$key]['perHour'][$hour] ?? 0) + 1;
                $groups[$key]['firstSeen'] = $time;
            } else {
                $groups[$key] = ['class' => $class, 'message' => $this->summary($message), 'location' => $location, 'count' => 1, 'perDay' => [$record->day => 1], 'perHour' => [$hour => 1], 'firstSeen' => $time, 'newest' => $record];
            }

            return ReadStepEnum::Continue;
        });

        // Records come newest first, so the groups already are in the order of their newest entry; uasort() is stable.
        if ($query->sort === ExceptionSortEnum::Count) {
            uasort($groups, static fn (array $first, array $second): int => $second['count'] <=> $first['count']);
        }

        $result = [];
        $characters = 0;
        $oneDay = $read->from === $read->until;

        foreach (array_slice($groups, 0, $query->limit) as $group) {
            $sample = $this->monologRecordService->shorten($group['newest']);

            if ($result !== [] && $characters + strlen($sample->text) > $this->limits->pageCharacters) {
                $sample = null;
            } else {
                $characters += strlen($sample->text);
            }

            ksort($group['perDay']);
            ksort($group['perHour']);

            $result[] = new ExceptionGroupDto(
                class: $group['class'],
                message: $group['message'],
                location: $group['location'],
                count: $group['count'],
                perDay: $group['perDay'],
                perHour: $oneDay ? $group['perHour'] : null,
                firstSeen: $group['firstSeen'],
                lastSeen: $group['newest']->day.' '.$group['newest']->time,
                sample: $sample,
            );
        }

        return new ExceptionGroupsDto(
            meta: new LogPeriodMetaDto(
                ...$this->logRedactionService->maskMeta(),
                source: $read->source,
                from: $read->from,
                until: $read->until,
                oldestDay: $read->oldestDay,
                incomplete: $read->incomplete,
                readBackTo: $read->readBackTo,
            ),
            groups: $result,
            totalGroups: count($groups),
            note: $this->note(),
        );
    }

    /**
     * The masked class, the raw message and the masked location of the exception the record was logged with.
     * A record logged without one, or with one this cannot read, has no class nor location and the message it was logged with.
     *
     * @return array{string|null, string, string|null}
     */
    private function describe(MonologRecordDto $record): array
    {
        $exception = $this->monologRecordService->exception($record);

        if (! $exception instanceof MonologExceptionDto) {
            return [null, $this->monologRecordService->loggedMessage($record), null];
        }

        return [
            $this->logRedactionService->redact($exception->class),
            $exception->message,
            $exception->location === null ? null : $this->logRedactionService->redact($exception->location),
        ];
    }

    /**
     * The message as the group shows it: masked first, so a marker never cuts a secret or an address short of its mask.
     */
    private function summary(string $message): string
    {
        $summary = Str::of($this->logRedactionService->redact($message))
            ->replaceMatches('~(?<![\w./\\\\-])'.preg_quote($this->basePath, '~').'[\\\\/]~', '');

        foreach (self::MARKERS as $pattern => $marker) {
            $summary = $summary->replaceMatches($pattern, $marker);
        }

        return $summary->squish()->limit($this->limits->lineCharacters, '…')->value();
    }

    private function note(): string
    {
        return sprintf(self::NOTE, number_format($this->limits->lineCharacters), number_format($this->limits->pageCharacters), $this->limits->scanBudget());
    }
}
