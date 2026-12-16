<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
use Fkrzski\LaravelMcpOps\Support\Logs\CaddyFormat;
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
            self::Console, self::Caddy => false,
        };
    }

    public function implementation(): LogFormat
    {
        return match ($this) {
            self::Monolog => new MonologFormat,
            self::Console => new ConsoleFormat,
            self::Caddy => new CaddyFormat,
        };
    }
}
