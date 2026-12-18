<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

enum DurationUnitEnum: string
{
    case Seconds = 's';

    case Milliseconds = 'ms';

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
