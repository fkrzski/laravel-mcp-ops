<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

enum LogFormatEnum: string
{
    /** Laravel's log records: a header with the time and the level, then the message and any stack trace. */
    case Monolog = 'monolog';

    /** Lines of artisan console output, as a process manager writes them. */
    case Console = 'console';

    /** JSON lines of the access log of Caddy or FrankenPHP, among the other lines of the server: one handled request each. */
    case Access = 'access';

    public function hasLevels(): bool
    {
        return match ($this) {
            self::Monolog => true,
            self::Console, self::Access => false,
        };
    }
}
