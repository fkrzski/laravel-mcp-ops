<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;

mutates(LogPeriod::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
});

it('reads the days asked for, from the start of the first one', function (string $from, string $until, string $first, string $last): void {
    $period = LogPeriod::fromInput($from, $until);

    expect([$period->from?->toDateTimeString(), $period->until->toDateTimeString()])->toBe([$first, $last]);
})->with([
    'nothing asked for, today' => ['', '', '2026-11-05 00:00:00', '2026-11-05 00:00:00'],
    'only the last day, that day alone' => ['', '2026-11-03', '2026-11-03 00:00:00', '2026-11-03 00:00:00'],
    'only the first day, up to today' => ['2026-11-01', '', '2026-11-01 00:00:00', '2026-11-05 00:00:00'],
    'both days' => ['2026-11-01', '2026-11-03', '2026-11-01 00:00:00', '2026-11-03 00:00:00'],
    'one day twice' => ['2026-11-03', '2026-11-03', '2026-11-03 00:00:00', '2026-11-03 00:00:00'],
]);

it('refuses a period that starts after it ends', function (string $from, string $until): void {
    LogPeriod::fromInput($from, $until);
})->throws(InvalidLogPeriodException::class, 'The period cannot start after it ends.')->with([
    'both days' => ['2026-11-04', '2026-11-03'],
    'a first day after today' => ['2026-11-06', ''],
]);

it('reaches back over the whole log to the oldest day of the source, up to today', function (): void {
    $period = LogPeriod::wholeLog();

    expect([$period->from, $period->until->toDateTimeString()])->toBe([null, '2026-11-05 00:00:00']);
});
