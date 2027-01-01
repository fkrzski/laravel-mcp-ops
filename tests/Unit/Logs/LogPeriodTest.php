<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;

mutates(LogPeriod::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
});

it('covers all that each end names, a day, a minute or a second', function (string $from, string $until, string $first, string $last): void {
    $period = LogPeriod::fromInput($from, $until);

    expect([$period->start(), $period->end()])->toBe([$first, $last])
        ->and([$period->from->format('Y-m-d H:i:s.u'), $period->until->format('Y-m-d H:i:s.u')])->toBe([$first.'.000000', $last.'.000000']);
})->with([
    'nothing asked for, today' => ['', '', '2026-11-05 00:00:00', '2026-11-05 23:59:59'],
    'only the last day, that day alone' => ['', '2026-11-03', '2026-11-03 00:00:00', '2026-11-03 23:59:59'],
    'only the first day, up to today' => ['2026-11-01', '', '2026-11-01 00:00:00', '2026-11-05 23:59:59'],
    'both days' => ['2026-11-01', '2026-11-03', '2026-11-01 00:00:00', '2026-11-03 23:59:59'],
    'one day twice' => ['2026-11-03', '2026-11-03', '2026-11-03 00:00:00', '2026-11-03 23:59:59'],
    'both minutes' => ['2026-11-03 14:00', '2026-11-03 16:30', '2026-11-03 14:00:00', '2026-11-03 16:30:59'],
    'both seconds' => ['2026-11-03 14:00:10', '2026-11-03 16:30:20', '2026-11-03 14:00:10', '2026-11-03 16:30:20'],
    'a day and a minute' => ['2026-11-03', '2026-11-04 16:30', '2026-11-03 00:00:00', '2026-11-04 16:30:59'],
    'a second and a day' => ['2026-11-03 14:00:10', '2026-11-04', '2026-11-03 14:00:10', '2026-11-04 23:59:59'],
    'only the last second, from the start of its day' => ['', '2026-11-03 16:30:20', '2026-11-03 00:00:00', '2026-11-03 16:30:20'],
    'only the first minute, up to the end of today' => ['2026-11-03 14:00', '', '2026-11-03 14:00:00', '2026-11-05 23:59:59'],
    'a second within the last minute' => ['2026-11-03 16:30:40', '2026-11-03 16:30', '2026-11-03 16:30:40', '2026-11-03 16:30:59'],
]);

it('refuses a period that starts after it ends', function (string $from, string $until): void {
    LogPeriod::fromInput($from, $until);
})->throws(InvalidLogPeriodException::class, 'The period cannot start after it ends.')->with([
    'both days' => ['2026-11-04', '2026-11-03'],
    'a first day after today' => ['2026-11-06', ''],
    'two times of one day' => ['2026-11-03 16:31', '2026-11-03 16:30'],
    'a time after the last second' => ['2026-11-03 16:30:21', '2026-11-03 16:30:20'],
]);

it('tells each end as it was asked for, a day as a day and a time to the second', function (string $from, string $until, string $metaFrom, string $metaUntil): void {
    $period = LogPeriod::fromInput($from, $until);

    expect([$period->metaFrom(), $period->metaUntil()])->toBe([$metaFrom, $metaUntil]);
})->with([
    'nothing' => ['', '', '2026-11-05', '2026-11-05'],
    'days' => ['2026-11-03', '2026-11-04', '2026-11-03', '2026-11-04'],
    'minutes' => ['2026-11-03 14:00', '2026-11-03 16:30', '2026-11-03 14:00:00', '2026-11-03 16:30:59'],
    'seconds' => ['2026-11-03 14:00:10', '2026-11-03 16:30:20', '2026-11-03 14:00:10', '2026-11-03 16:30:20'],
    'only the last time' => ['', '2026-11-03 16:30', '2026-11-03', '2026-11-03 16:30:59'],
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

it('goes on past its end by the clock where summer time ends', function (): void {
    $timezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Warsaw');

    try {
        // At 03:00 the clocks go back to 02:00.
        $period = LogPeriod::fromInput('2026-10-25 02:03', '2026-10-25 02:59');

        expect([$period->earliest(), $period->latest(), $period->next()->format('Y-m-d H:i:s')])->toBe(['2026-10-25 01:58:00', '2026-10-25 03:04:59', '2026-10-25 03:00:00']);
    } finally {
        date_default_timezone_set($timezone);
    }
});

it('tells whether it stays within one day', function (string $from, string $until, bool $withinOneDay): void {
    expect(LogPeriod::fromInput($from, $until)->isWithinOneDay())->toBe($withinOneDay);
})->with([
    'one day' => ['2026-11-03', '2026-11-03', true],
    'two days' => ['2026-11-03', '2026-11-04', false],
    'a part of a day' => ['2026-11-03 14:00', '2026-11-03 16:30', true],
    'an hour across midnight' => ['2026-11-03 23:30', '2026-11-04 00:30', false],
]);
