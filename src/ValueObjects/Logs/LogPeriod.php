<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Logs;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;

final readonly class LogPeriod
{
    /** The messages of rules(), as Laravel names only the first of several formats. */
    public const array MESSAGES = ['date_format' => 'The :attribute field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.'];

    /** What the note of a tool that counts tells once it read scan_bytes. */
    public const string READING_ON = 'then meta.incomplete is true and the numbers leave out everything older than meta.readBackTo. To read on, call again with until set to it as it is; the second it names can count in both answers.';

    private const string DAY = 'Y-m-d';

    private const string TIME = 'Y-m-d H:i:s';

    /** How far out of order the records of a log can be: Apache logs a request once it is answered but with the time it came in, and several processes can write to one log. */
    private const int DISORDER_MINUTES = 5;

    /**
     * @param  CarbonImmutable  $from  The first second.
     * @param  CarbonImmutable  $until  The last second.
     * @param  string  $fromFormat  The one meta tells from in: a day as a day, and a time to the second.
     * @param  string  $untilFormat  The one meta tells until in.
     */
    private function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $until,
        private string $fromFormat = self::DAY,
        private string $untilFormat = self::DAY,
    ) {}

    /**
     * The period a tool was asked for, each end a day, a minute or a second as rules() let it through, or empty when left out.
     * until covers all it names and defaults to today, and from defaults to the start of the day of until.
     *
     * @throws InvalidLogPeriodException
     */
    public static function fromInput(string $from, string $until): self
    {
        $last = match (strlen($until)) {
            0 => CarbonImmutable::today()->endOfDay(),
            10 => CarbonImmutable::parse($until)->endOfDay(),
            16 => CarbonImmutable::parse($until)->endOfMinute(),
            default => CarbonImmutable::parse($until),
        };
        $first = $from === '' ? $last->startOfDay() : CarbonImmutable::parse($from);

        if ($first->isAfter($last)) {
            throw new InvalidLogPeriodException('The period cannot start after it ends.');
        }

        return new self($first, $last->startOfSecond(), self::metaFormat($from), self::metaFormat($until));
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
        $rules = ['date_format:Y-m-d,Y-m-d H:i,Y-m-d H:i:s', 'before_or_equal:now'];

        return ['from' => $rules, 'until' => $rules];
    }

    /**
     * The forms an end of a period takes, for the descriptions of the arguments.
     */
    public static function forms(): string
    {
        return 'a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s, in '.date_default_timezone_get();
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

    /**
     * The second after the last one, for a store that can hold fractions of a second.
     */
    public function next(): CarbonImmutable
    {
        return $this->clock($this->until)->addSecond();
    }

    public function isWithinOneDay(): bool
    {
        return $this->from->isSameDay($this->until);
    }

    public function metaFrom(): string
    {
        return $this->from->format($this->fromFormat);
    }

    public function metaUntil(): string
    {
        return $this->until->format($this->untilFormat);
    }

    private static function metaFormat(string $asked): string
    {
        return strlen($asked) > 10 ? self::TIME : self::DAY;
    }

    /**
     * The time a clock shows, in a timezone that never turns it back: five minutes after 02:58 would be 02:03 in the night summer time ends.
     */
    private function clock(CarbonImmutable $time): CarbonImmutable
    {
        return $time->shiftTimezone('UTC');
    }
}
