<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Logs;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;

final readonly class LogPeriod
{
    private const string TIME = 'Y-m-d H:i:s';

    /** How far out of order the records of a log can be: Apache logs a request once it is answered but with the time it came in, and several processes can write to one log. */
    private const int DISORDER_MINUTES = 5;

    /**
     * @param  CarbonImmutable  $from  The first second.
     * @param  CarbonImmutable  $until  The last second.
     */
    private function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $until,
    ) {}

    /**
     * The days a tool was asked for, each Y-m-d as rules() let it through or empty when left out: until defaults to today, from to until.
     *
     * @throws InvalidLogPeriodException
     */
    public static function fromInput(string $from, string $until): self
    {
        $last = ($until === '' ? CarbonImmutable::today() : CarbonImmutable::parse($until))->endOfDay()->startOfSecond();
        $first = $from === '' ? $last->startOfDay() : CarbonImmutable::parse($from);

        if ($first->isAfter($last)) {
            throw new InvalidLogPeriodException('The period cannot start after it ends.');
        }

        return new self($first, $last);
    }

    /**
     * Every day a source still holds, up to today; today alone while it tells no oldest day.
     */
    public static function wholeLog(?string $oldestDay): self
    {
        $today = CarbonImmutable::today();

        return new self($oldestDay === null ? $today : CarbonImmutable::parse($oldestDay), $today->endOfDay()->startOfSecond());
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

    /**
     * The first second as the records of a log tell their time, which sorts as text.
     */
    public function start(): string
    {
        return $this->from->format(self::TIME);
    }

    /**
     * The last second as the records of a log tell their time.
     */
    public function end(): string
    {
        return $this->until->format(self::TIME);
    }

    /**
     * The time past which nothing older can fall inside the period.
     */
    public function earliest(): string
    {
        return $this->clock($this->from)->subMinutes(self::DISORDER_MINUTES)->format(self::TIME);
    }

    /**
     * The time past which nothing newer can hide a record of the period behind it.
     */
    public function latest(): string
    {
        return $this->clock($this->until)->addMinutes(self::DISORDER_MINUTES)->format(self::TIME);
    }

    public function isWithinOneDay(): bool
    {
        return $this->from->isSameDay($this->until);
    }

    public function metaFrom(): string
    {
        return $this->from->toDateString();
    }

    public function metaUntil(): string
    {
        return $this->until->toDateString();
    }

    /**
     * The time a clock shows, in a timezone that never turns it back: five minutes after 02:58 would be 02:03 in the night summer time ends.
     */
    private function clock(CarbonImmutable $time): CarbonImmutable
    {
        return $time->shiftTimezone('UTC');
    }
}
