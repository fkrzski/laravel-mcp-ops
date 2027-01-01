<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Queues;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologExceptionDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobGroupDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobGroupsDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobPeriodMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobQueryDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\StoredFailedJobDto;
use Fkrzski\LaravelMcpOps\Enums\Queues\FailedJobSortEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\MessageSummary;
use Fkrzski\LaravelMcpOps\Support\Queues\FailedJobConfig;
use Illuminate\Support\Str;

final readonly class FailedJobGroupService
{
    private const int NEWEST_IDS = 5;

    private const string NOTE = 'The failed jobs of the period that the store in queue.failed still holds: one that was retried, forgotten or pruned has left it, so every number covers only what is left. The jobs of one name that failed with the same exception class at the same location share a group. location is the first place outside vendor/ and the entry files (artisan, public/), looking at where the exception was thrown and then at its stack frames; without such a place the jobs are grouped by the message instead. class, message and location are those of the exception the job failed with; its causes only show in the sample, where they come first and that exception last, after Next. job is null for a payload whose name cannot be read. The arguments of a job never leave the application. message is the one of the newest job, masked, cut at %s characters, with numbers, UUIDs and hex strings replaced by [number], [uuid] and [hex]; location and the paths in message are relative to the application. perDay counts by the days the jobs failed on; for a period of one day (from = until) perHour counts by the hours, and for a longer one it is null. queues counts the jobs of each connection:queue. newestIds holds the IDs of the newest %d, for a person to pass to queue:retry. sample is the exception of the newest job, masked and cut short as an entry of log-entries; once the samples hold about %s characters, the next ones are null. Counting goes back from the newest job but stops after reading %s: then meta.incomplete is true and the numbers leave out everything older than meta.readBackTo, so ask for fewer days.';

    public function __construct(
        private FailedJobStoreService $failedJobStoreService,
        private MonologRecordService $monologRecordService,
        private LogRedactionService $logRedactionService,
        private MessageSummary $messageSummary,
        private FailedJobConfig $config,
        private LogLimits $limits,
    ) {}

    public function groups(FailedJobQueryDto $query): FailedJobGroupsDto
    {
        /** @var array<string, array{job: string|null, class: string|null, message: string, location: string|null, count: int, perDay: array<string, int>, perHour: array<string, int>, firstSeen: string, queues: array<string, int>, ids: list<string>, newest: StoredFailedJobDto}> $groups */
        $groups = [];
        $oldestDay = $this->failedJobStoreService->oldestDay();
        $until = $query->period->until;
        $from = $query->period->from ?? ($oldestDay === null ? $until : CarbonImmutable::parse($oldestDay));
        $start = $from->format('Y-m-d H:i:s');
        $scanned = 0;
        $oldest = null;
        $readBackTo = null;

        foreach ($this->failedJobStoreService->failedBefore($until->addDay()) as $failedJob) {
            // Jobs come in the order they failed, so nothing older falls inside the period.
            if ($failedJob->failedAt < $start) {
                break;
            }

            if ($scanned >= $this->limits->scanBytes) {
                $readBackTo = $oldest;

                break;
            }

            $scanned += $failedJob->bytes;
            $oldest = $failedJob->failedAt;

            [$job, $class, $message, $location] = $this->describe($failedJob);
            // A location never equals a message, whose numbers are already markers.
            $key = implode("\0", [$job, $class, $location ?? $message]);
            $queue = $this->logRedactionService->redact($failedJob->connection.':'.$failedJob->queue);
            $day = substr($failedJob->failedAt, 0, 10);
            // Keyed by the hour alone, so a longer period, whose perHour is dropped, still holds at most 24.
            $hour = substr($failedJob->failedAt, 11, 2);

            if (! isset($groups[$key])) {
                $groups[$key] = ['job' => $job, 'class' => $class, 'message' => $message, 'location' => $location, 'count' => 1, 'perDay' => [$day => 1], 'perHour' => [$hour => 1], 'firstSeen' => $failedJob->failedAt, 'queues' => [$queue => 1], 'ids' => [$failedJob->id], 'newest' => $failedJob];

                continue;
            }

            $groups[$key]['count']++;
            $groups[$key]['perDay'][$day] = ($groups[$key]['perDay'][$day] ?? 0) + 1;
            $groups[$key]['perHour'][$hour] = ($groups[$key]['perHour'][$hour] ?? 0) + 1;
            $groups[$key]['queues'][$queue] = ($groups[$key]['queues'][$queue] ?? 0) + 1;
            $groups[$key]['firstSeen'] = $failedJob->failedAt;

            if ($groups[$key]['count'] <= self::NEWEST_IDS) {
                $groups[$key]['ids'][] = $failedJob->id;
            }
        }

        // Jobs come newest first, so the groups already are in the order of their newest one; uasort() is stable.
        if ($query->sort === FailedJobSortEnum::Count) {
            uasort($groups, static fn (array $first, array $second): int => $second['count'] <=> $first['count']);
        }

        $result = [];
        $characters = 0;
        $oneDay = $from->isSameDay($until);

        foreach (array_slice($groups, 0, $query->limit) as $group) {
            $sample = $this->monologRecordService->shortenException($group['newest']->exception);

            if ($result !== [] && $characters + strlen($sample) > $this->limits->pageCharacters) {
                $sample = null;
            } else {
                $characters += strlen($sample);
            }

            ksort($group['perDay']);
            ksort($group['perHour']);
            arsort($group['queues']);

            $result[] = new FailedJobGroupDto(
                job: $group['job'],
                class: $group['class'],
                message: $group['message'],
                location: $group['location'],
                count: $group['count'],
                perDay: $group['perDay'],
                perHour: $oneDay ? $group['perHour'] : null,
                firstSeen: $group['firstSeen'],
                lastSeen: $group['newest']->failedAt,
                queues: $group['queues'],
                newestIds: $group['ids'],
                sample: $sample,
            );
        }

        return new FailedJobGroupsDto(
            meta: new FailedJobPeriodMetaDto(
                ...$this->logRedactionService->maskMeta(),
                driver: $this->config->driver,
                from: $from->toDateString(),
                until: $until->toDateString(),
                oldestDay: $oldestDay,
                incomplete: $readBackTo !== null,
                readBackTo: $readBackTo,
            ),
            groups: $result,
            totalGroups: count($groups),
            note: sprintf(self::NOTE, number_format($this->limits->lineCharacters), self::NEWEST_IDS, number_format($this->limits->pageCharacters), $this->limits->scanBudget()),
        );
    }

    /**
     * The masked name of the job with the class, the summed up message and the location of the exception it failed with.
     * An exception this cannot read, such as one cut short by its column, has no class nor location, and its first line for a message.
     *
     * @return array{string|null, string|null, string, string|null}
     */
    private function describe(StoredFailedJobDto $failedJob): array
    {
        $job = $failedJob->name === null ? null : $this->logRedactionService->redact($failedJob->name);
        $exception = $this->monologRecordService->printedException($failedJob->exception);

        if (! $exception instanceof MonologExceptionDto) {
            return [$job, null, $this->messageSummary->of(Str::before($failedJob->exception, "\n")), null];
        }

        return [
            $job,
            $this->logRedactionService->redact($exception->class),
            $this->messageSummary->of($exception->message),
            $exception->location === null ? null : $this->logRedactionService->redact($exception->location),
        ];
    }
}
