<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Health;

/**
 * One queue of mcp-ops.health.queues, which the health tool counts the jobs of.
 */
final readonly class MonitoredQueue
{
    public function __construct(
        public string $connection,
        public string $queue,
    ) {}

    /**
     * As queue:monitor reads its queues: connection:queue, or a queue alone, on the default connection.
     */
    public static function fromConfig(string $entry, string $defaultConnection): self
    {
        $parts = explode(':', $entry, 2);

        return count($parts) === 2 ? new self($parts[0], $parts[1]) : new self($defaultConnection, $entry);
    }
}
