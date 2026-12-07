<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Schedule;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduleRunDto;
use Fkrzski\LaravelMcpOps\Enums\Schedule\RunResultEnum;

/**
 * Collects the newest run of each task from the output of schedule:run, handed over line by line newest first; it keeps what one read found, so each read takes a new one.
 */
final class ScheduleRunCollector
{
    /** How runTimeForHumans() writes a run time: milliseconds below a second, otherwise CarbonInterval's short units, e.g. 1m 3s. */
    private const string DURATION = '\d+(?:\.\d+)?ms|\d+[a-z]+(?: \d+[a-z]+)*';

    /** The end of a run that schedule:work wrote on a line of its own, as the next schedule:run had ended the line of its start. */
    private const string END_LINE = '~^ *\.* *(?<duration>'.self::DURATION.') (?<result>DONE|FAIL)$~';

    /** The times of the log and the run times are cut to whole seconds. */
    private const int SLACK_SECONDS = 2;

    /** @var array<string, int> The log keys whose newest run was not read yet. */
    private array $pending;

    /** @var array<string, ScheduleRunDto> The runs whose line told their end. */
    private array $runs = [];

    /** @var array<string, string> The start of each newest run whose line another run of schedule:run ended. */
    private array $splitStarts = [];

    /** @var list<array{at: int, before: int|null, result: RunResultEnum, duration: string}> Newest first, as timestamps. */
    private array $ends = [];

    /** The time of the newest line read so far that tells one of its own. */
    private ?int $newerStart = null;

    /**
     * @param  list<string>  $logKeys  What schedule:run writes between the brackets of the Running line of each task.
     */
    public function __construct(array $logKeys)
    {
        $this->pending = array_flip($logKeys);
    }

    /**
     * Takes the next line, older than every one before it.
     */
    public function add(ConsoleLineDto $consoleLine): void
    {
        $text = $consoleLine->text;
        $time = CarbonImmutable::parse($consoleLine->day)->setTimeFromTimeString($consoleLine->time)->getTimestamp();

        if (preg_match(self::END_LINE, $text, $end) === 1) {
            // It was written after the line above it and before the next line that tells its start.
            $this->ends[] = [
                'at' => $time,
                'before' => $this->newerStart,
                'result' => RunResultEnum::from(strtolower($end['result'])),
                'duration' => $end['duration'],
            ];
        }

        // A Running line split by another run of schedule:run can carry the start of that one too; the later one is the newer.
        preg_match_all($this->runningLine(array_keys($this->pending)), $text, $lines, PREG_SET_ORDER);

        foreach (array_reverse($lines) as $line) {
            if (isset($this->pending[$line['key']])) {
                // The run time and the result come together, and only once the run ended.
                if (isset($line['result'])) {
                    $this->runs[$line['key']] = new ScheduleRunDto($line['time'], RunResultEnum::from(strtolower($line['result'])), $line['duration']);
                } else {
                    $this->splitStarts[$line['key']] = $line['time'];
                }

                unset($this->pending[$line['key']]);
            }
        }

        if ($consoleLine->ownTime) {
            $this->newerStart = $time;
        }
    }

    /**
     * Whether the newest run of every task was read, so older lines can only tell older runs.
     */
    public function foundAll(): bool
    {
        return $this->pending === [];
    }

    /**
     * A split run gets the end its start and run time fit, if the log holds one yet; an end goes to one run only.
     *
     * @return array<string, ScheduleRunDto> The newest run of each log key that the lines held.
     */
    public function runs(): array
    {
        $runs = $this->runs;
        $ends = $this->ends;

        foreach ($this->fits() as ['key' => $key, 'end' => $index]) {
            if (! isset($runs[$key]) && isset($ends[$index])) {
                $runs[$key] = new ScheduleRunDto($this->splitStarts[$key], $ends[$index]['result'], $ends[$index]['duration']);
                unset($ends[$index]);
            }
        }

        foreach ($this->splitStarts as $key => $startedAt) {
            $runs[$key] ??= new ScheduleRunDto($startedAt, null, null);
        }

        return $runs;
    }

    /**
     * Each split run with each end its start and run time fit, those that add up closest to the line above the end first.
     *
     * @return list<array{key: string, end: int, gap: int}>
     */
    private function fits(): array
    {
        $fits = [];

        foreach ($this->ends as $index => $end) {
            foreach ($this->splitStarts as $key => $startedAt) {
                $endedAt = CarbonImmutable::parse($startedAt)->add(CarbonInterval::fromString($end['duration']))->getTimestamp();

                if ($endedAt >= $end['at'] - self::SLACK_SECONDS && ($end['before'] === null || $endedAt <= $end['before'] + self::SLACK_SECONDS)) {
                    $fits[] = ['key' => $key, 'end' => $index, 'gap' => abs($endedAt - $end['at'])];
                }
            }
        }

        usort($fits, static fn (array $fit, array $other): int => $fit['gap'] <=> $other['gap']);

        return $fits;
    }

    /**
     * The line ScheduleRunCommand::runEvent() writes for one of the keys: the time, the key, then the dots, the run time and the result once the run ended.
     *
     * @param  list<int|string>  $keys  An array key of digits alone turns into an integer.
     */
    private function runningLine(array $keys): string
    {
        $keys = implode('|', array_map(static fn (int|string $key): string => preg_quote((string) $key, '~'), $keys));

        return '~(?<time>\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) Running \[(?<key>'.$keys.')\](?: in background)?(?: *\.* *(?<duration>'.self::DURATION.') (?<result>DONE|FAIL)\b)?~';
    }
}
