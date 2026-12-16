<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

/**
 * The unit a web server writes the time it took to answer a request in.
 */
enum DurationUnitEnum: string
{
    /** As nginx writes $request_time and Apache %T. */
    case Seconds = 's';

    /** As Apache writes %{ms}T. */
    case Milliseconds = 'ms';

    /** As Apache writes %D. */
    case Microseconds = 'us';

    public function seconds(float $duration): float
    {
        return match ($this) {
            self::Seconds => $duration,
            self::Milliseconds => $duration / 1_000,
            self::Microseconds => $duration / 1_000_000,
        };
    }
}
