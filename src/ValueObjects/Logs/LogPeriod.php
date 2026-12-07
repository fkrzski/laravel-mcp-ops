<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Logs;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;

/**
 * The whole days a read of a log source covers, from the start of the first one to the end of the last.
 */
final readonly class LogPeriod
{
    /**
     * @param  CarbonImmutable|null  $from  The start of the first day; null reaches back to the oldest day of the source.
     * @param  CarbonImmutable  $until  The start of the last day, read whole.
     */
    private function __construct(
        public ?CarbonImmutable $from,
        public CarbonImmutable $until,
    ) {}

    /**
     * The days a tool was asked for, each Y-m-d as rules() let it through or empty when left out: until defaults to today, from to until.
     *
     * @throws InvalidLogPeriodException
     */
    public static function fromInput(string $from, string $until): self
    {
        $last = $until === '' ? CarbonImmutable::today() : CarbonImmutable::parse($until);
        $first = $from === '' ? $last : CarbonImmutable::parse($from);

        if ($first->isAfter($last)) {
            throw new InvalidLogPeriodException('The period cannot start after it ends.');
        }

        return new self($first, $last);
    }

    /**
     * Every day the source still holds, up to today.
     */
    public static function wholeLog(): self
    {
        return new self(null, CarbonImmutable::today());
    }

    /**
     * The rules of the from and until arguments of a tool, which both may be left out.
     *
     * @return array{from: list<string>, until: list<string>}
     */
    public static function rules(): array
    {
        return [
            'from' => ['date_format:Y-m-d', 'before_or_equal:today'],
            'until' => ['date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }
}
