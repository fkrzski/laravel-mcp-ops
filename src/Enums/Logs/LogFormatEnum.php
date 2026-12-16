<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
use Fkrzski\LaravelMcpOps\Support\Logs\CaddyFormat;
use Fkrzski\LaravelMcpOps\Support\Logs\CombinedFormat;
use Fkrzski\LaravelMcpOps\Support\Logs\ConsoleFormat;
use Fkrzski\LaravelMcpOps\Support\Logs\MonologFormat;

enum LogFormatEnum: string
{
    /** Laravel's log records: a header with the time and the level, then the message and any stack trace. */
    case Monolog = 'monolog';

    /** Lines of artisan console output, as a process manager writes them. */
    case Console = 'console';

    /** JSON lines of the access log of Caddy or FrankenPHP, among the other lines of the server: one handled request each. */
    case Caddy = 'caddy';

    /** Lines of the access log of nginx or Apache that start as the combined format does: one handled request each. */
    case Combined = 'combined';

    /**
     * The format a source names in its config, where access still names caddy, as it did in 0.1.
     */
    public static function fromConfig(string $name): ?self
    {
        return self::tryFrom($name === 'access' ? self::Caddy->value : $name);
    }

    public function hasLevels(): bool
    {
        return match ($this) {
            self::Monolog => true,
            self::Console, self::Caddy, self::Combined => false,
        };
    }

    /**
     * @param  DurationUnitEnum|null  $durationUnit  The unit of the time the server took that ends each combined line, if it writes one.
     */
    public function implementation(?DurationUnitEnum $durationUnit = null): LogFormat
    {
        return match ($this) {
            self::Monolog => new MonologFormat,
            self::Console => new ConsoleFormat,
            self::Caddy => new CaddyFormat,
            self::Combined => new CombinedFormat($durationUnit),
        };
    }
}
