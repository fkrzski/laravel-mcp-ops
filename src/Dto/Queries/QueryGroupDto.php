<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queries;

final readonly class QueryGroupDto
{
    /**
     * @param  string|null  $connection  The name of the connection the queries ran on; null when the records name none.
     * @param  string  $sql  With its placeholder lists and insert rows collapsed and its whitespace squeezed, masked and cut short.
     * @param  int  $queries  Every slow query of the group, the ones without a location or origin included.
     * @param  array<string, int>  $perDay  Queries per day of the log's timestamps, Y-m-d, oldest first; a day without any is left out.
     * @param  array<string, int>|null  $perHour  Queries per hour of the log's timestamps, H, oldest first, for a period of one day; null for a longer one.
     * @param  float  $totalMs  The sum of the times of the queries, in milliseconds.
     * @param  float  $p50Ms  The time half of the queries took at most, by the nearest rank.
     * @param  float  $p95Ms  The time 95% of them took at most.
     * @param  float  $maxMs  The time of the slowest one.
     * @param  array<string, int>  $locations  The places in the application that ran the most queries, most first, at most five.
     * @param  array<string, int>  $origins  The requests, jobs and commands that ran the most queries, most first, at most five.
     */
    public function __construct(
        public ?string $connection,
        public string $sql,
        public int $queries,
        public array $perDay,
        public ?array $perHour,
        public float $totalMs,
        public float $p50Ms,
        public float $p95Ms,
        public float $maxMs,
        public array $locations,
        public array $origins,
    ) {}
}
