<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;

mutates(LogPeriod::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
});

it('reads the days asked for, from the first second to the last one', function (string $from, string $until, string $first, string $last): void {
    $period = LogPeriod::fromInput($from, $until);

    expect([$period->start(), $period->end()])->toBe([$first, $last])
        ->and([$period->from->format('Y-m-d H:i:s.u'), $period->until->format('Y-m-d H:i:s.u')])->toBe([$first.'.000000', $last.'.000000']);
})->with([
    'nothing asked for, today' => ['', '', '2026-11-05 00:00:00', '2026-11-05 23:59:59'],
    'only the last day, that day alone' => ['', '2026-11-03', '2026-11-03 00:00:00', '2026-11-03 23:59:59'],
    'only the first day, up to today' => ['2026-11-01', '', '2026-11-01 00:00:00', '2026-11-05 23:59:59'],
    'both days' => ['2026-11-01', '2026-11-03', '2026-11-01 00:00:00', '2026-11-03 23:59:59'],
    'one day twice' => ['2026-11-03', '2026-11-03', '2026-11-03 00:00:00', '2026-11-03 23:59:59'],
]);

it('refuses a period that starts after it ends', function (string $from, string $until): void {
    LogPeriod::fromInput($from, $until);
})->throws(InvalidLogPeriodException::class, 'The period cannot start after it ends.')->with([
    'both days' => ['2026-11-04', '2026-11-03'],
    'a first day after today' => ['2026-11-06', ''],
]);

it('reaches back over the whole log to the oldest day of the source, up to today', function (?string $oldestDay, string $first): void {
    $period = LogPeriod::wholeLog($oldestDay);

    expect([$period->start(), $period->end()])->toBe([$first, '2026-11-05 23:59:59'])
        ->and($period->until->microsecond)->toBe(0);
})->with([
    'a source that tells its oldest day' => ['2026-11-02', '2026-11-02 00:00:00'],
    'a source that tells no day' => [null, '2026-11-05 00:00:00'],
]);

it('reaches five minutes past both of its ends for the records out of order', function (): void {
    $period = LogPeriod::fromInput('2026-11-03', '2026-11-04');

    expect([$period->earliest(), $period->latest()])->toBe(['2026-11-02 23:55:00', '2026-11-05 00:04:59']);
});

it('tells whether it stays within one day', function (string $from, string $until, bool $withinOneDay): void {
    expect(LogPeriod::fromInput($from, $until)->isWithinOneDay())->toBe($withinOneDay);
})->with([
    'one day' => ['2026-11-03', '2026-11-03', true],
    'two days' => ['2026-11-03', '2026-11-04', false],
]);
