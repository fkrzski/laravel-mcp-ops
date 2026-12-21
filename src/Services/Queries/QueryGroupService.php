<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Queries;

use Fkrzski\LaravelMcpOps\Dto\Logs\LogPeriodMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Dto\Queries\QueryGroupDto;
use Fkrzski\LaravelMcpOps\Dto\Queries\QueryGroupsDto;
use Fkrzski\LaravelMcpOps\Dto\Queries\SlowQueryQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\ReadStepEnum;
use Fkrzski\LaravelMcpOps\Enums\Queries\QuerySortEnum;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Percentiles;
use Fkrzski\LaravelMcpOps\Support\Queries\SlowQueryConfig;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Support\Str;

final readonly class QueryGroupService
{
    private const string MESSAGE = 'Slow query';

    /** The first JSON object, as the extra of a record can follow its context. */
    private const string CONTEXT = '~^(?<object>\{(?:[^{}"]++|"(?:[^"\\\\]++|\\\\.)*+"|(?&object))*+\})~';

    /** A list of placeholders after in, in SQL whose whitespace is already single spaces. */
    private const string PLACEHOLDER_LIST = '~\b(in\s?)\(\s?\?(?:\s?,\s?\?)+\s?\)~i';

    /** The rows of an insert after its first one, when each is the same as the first. */
    private const string INSERT_ROWS = '~\b(values\s?)(\((?:[^()]++|(?2))*+\))(?:\s?,\s?\2)++~i';

    private const int MOST_FREQUENT = 5;

    private const string NOTE = "Slow queries of the period, from the Slow query records of the recorder in meta.source, one group per connection and SQL. The recorder logs only the queries slower than its threshold, so every number covers those alone and tells nothing of the faster runs of the same SQL. sql holds ? for every value: the records never carry the bindings or the literals of a query. A list of placeholders collapses to one, in (?, ?) to in (?), as do the rows of an insert, values (?, ?), (?, ?) to values (?, ?), and every run of whitespace becomes one space, so queries that differ in nothing else share a group. sql is masked and cut at %s characters. queries counts every query of the group; totalMs is the sum of their times, and p50Ms, p95Ms and maxMs are their times by the nearest rank, all in milliseconds. locations names the five places outside vendor/ that ran the most of them, relative to the application, and origins the five requests, by method and route, jobs and commands that did; a query without one only counts in queries. perDay counts by the days of the log's own timestamps; for a period of one day (from = until) perHour counts by their hours, and for a longer one it is null. Groups that tie keep the one that ran last first. Counting reads the whole period but stops after %s of log: then meta.incomplete is true and the numbers leave out everything older than meta.readBackTo, so ask for fewer days.";

    private const string SOURCE_ERROR = 'mcp-ops.slow_queries.source must name a source of mcp-ops.sources in the monolog format, which holds the records of the slow query recorder.';

    public function __construct(
        private LogReaderService $logReaderService,
        private MonologRecordService $monologRecordService,
        private LogRedactionService $logRedactionService,
        private LogSources $sources,
        private LogLimits $limits,
        private SlowQueryConfig $config,
    ) {}

    /**
     * @throws InvalidLogConfigException
     * @throws UnreadableLogException
     */
    public function groups(SlowQueryQueryDto $query): QueryGroupsDto
    {
        /** @var array<string, array{connection: string|null, sql: string, perDay: array<string, int>, perHour: array<string, int>, times: list<int|float>, locations: array<string, int>, origins: array<string, int>}> $groups */
        $groups = [];

        $read = $this->logReaderService->read($this->source(), $query->period, null, function (MonologRecordDto $record) use (&$groups): ReadStepEnum {
            $slowQuery = $this->slowQuery($record);

            if ($slowQuery === null) {
                return ReadStepEnum::Continue;
            }

            [$connection, $sql, $ms, $location, $origin] = $slowQuery;
            $key = "{$connection}\0{$sql}";
            // Keyed by the hour alone, so a longer period, whose perHour is dropped, still holds at most 24.
            $hour = substr($record->time, 0, 2);

            if (isset($groups[$key])) {
                $groups[$key]['perDay'][$record->day] = ($groups[$key]['perDay'][$record->day] ?? 0) + 1;
                $groups[$key]['perHour'][$hour] = ($groups[$key]['perHour'][$hour] ?? 0) + 1;
                $groups[$key]['times'][] = $ms;
            } else {
                $groups[$key] = ['connection' => $connection, 'sql' => $sql, 'perDay' => [$record->day => 1], 'perHour' => [$hour => 1], 'times' => [$ms], 'locations' => [], 'origins' => []];
            }

            if ($location !== null) {
                $groups[$key]['locations'][$location] = ($groups[$key]['locations'][$location] ?? 0) + 1;
            }

            if ($origin !== null) {
                $groups[$key]['origins'][$origin] = ($groups[$key]['origins'][$origin] ?? 0) + 1;
            }

            return ReadStepEnum::Continue;
        });

        $oneDay = $read->from === $read->until;
        $result = array_map(fn (array $group): QueryGroupDto => $this->group($group, $oneDay), $groups);

        // Records come newest first, so the groups already are in the order of their newest query; usort() is stable.
        usort($result, static fn (QueryGroupDto $first, QueryGroupDto $second): int => match ($query->sort) {
            QuerySortEnum::Total => $second->totalMs <=> $first->totalMs,
            QuerySortEnum::Count => $second->queries <=> $first->queries,
            QuerySortEnum::P95 => $second->p95Ms <=> $first->p95Ms,
        });

        return new QueryGroupsDto(
            meta: new LogPeriodMetaDto(
                ...$this->logRedactionService->maskMeta(),
                source: $read->source,
                from: $read->from,
                until: $read->until,
                oldestDay: $read->oldestDay,
                incomplete: $read->incomplete,
                readBackTo: $read->readBackTo,
            ),
            groups: array_slice($result, 0, $query->limit),
            totalGroups: count($result),
            note: sprintf(self::NOTE, number_format($this->limits->lineCharacters), $this->limits->scanBudget()),
        );
    }

    /**
     * @return LogSource<LogFormatEnum::Monolog>
     *
     * @throws InvalidLogConfigException
     */
    private function source(): LogSource
    {
        try {
            return $this->sources->for(ToolEnum::SlowQueries)->resolve((string) $this->config->source);
        } catch (InvalidLogConfigException) {
            throw new InvalidLogConfigException(self::SOURCE_ERROR);
        }
    }

    /**
     * The connection, the SQL in the shape its group takes, the time, the location and the origin of a Slow query record; null for any other record, or one without a time or SQL.
     *
     * @return array{string|null, string, int|float, string|null, string|null}|null
     */
    private function slowQuery(MonologRecordDto $record): ?array
    {
        if ($this->monologRecordService->loggedMessage($record) !== self::MESSAGE) {
            return null;
        }

        // Laravel's formatter writes the escaped line breaks of a context as they are, so the SQL of a query written over several lines spans as many.
        $context = str_replace("\n", '\n', Str::after(implode("\n", $record->lines), self::MESSAGE.' '));

        if (preg_match(self::CONTEXT, $context, $match) !== 1) {
            return null;
        }

        $context = json_decode($match['object'], true);

        if (! is_array($context) || ! is_string($sql = $context['sql'] ?? null) || ! is_int($ms = $context['ms'] ?? null) && ! is_float($ms)) {
            return null;
        }

        return [
            $this->text($context, 'connection'),
            Str::of($sql)->squish()->replaceMatches(self::PLACEHOLDER_LIST, '$1(?)')->replaceMatches(self::INSERT_ROWS, '$1$2')->value(),
            $ms,
            $this->text($context, 'location'),
            $this->text($context, 'origin'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $context
     */
    private function text(array $context, string $key): ?string
    {
        return is_string($context[$key] ?? null) ? $context[$key] : null;
    }

    /**
     * @param  array{connection: string|null, sql: string, perDay: array<string, int>, perHour: array<string, int>, times: list<int|float>, locations: array<string, int>, origins: array<string, int>}  $group
     */
    private function group(array $group, bool $oneDay): QueryGroupDto
    {
        $times = $group['times'];
        sort($times);
        ksort($group['perDay']);
        ksort($group['perHour']);

        return new QueryGroupDto(
            connection: $group['connection'],
            // Masked first, so the cut never leaves a secret short of its mask.
            sql: Str::limit($this->logRedactionService->redact($group['sql']), $this->limits->lineCharacters, '…'),
            queries: count($times),
            perDay: $group['perDay'],
            perHour: $oneDay ? $group['perHour'] : null,
            totalMs: round(array_sum($times), 2),
            p50Ms: Percentiles::nearestRank($times, 50),
            p95Ms: Percentiles::nearestRank($times, 95),
            maxMs: Percentiles::nearestRank($times, 100),
            locations: $this->mostFrequent($group['locations']),
            origins: $this->mostFrequent($group['origins']),
        );
    }

    /**
     * The texts counted most often, masked, the one seen last first on a tie: two that a mask makes the same count together.
     *
     * @param  array<string, int>  $counts  In the order they were first seen.
     * @return array<string, int>
     */
    private function mostFrequent(array $counts): array
    {
        $masked = [];

        foreach ($counts as $text => $count) {
            $text = $this->logRedactionService->redact($text);
            $masked[$text] = ($masked[$text] ?? 0) + $count;
        }

        // arsort() is stable, and the records came newest first.
        arsort($masked);

        return array_slice($masked, 0, self::MOST_FREQUENT);
    }
}
