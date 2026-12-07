<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Fkrzski\LaravelMcpOps\Contracts\Queues\HorizonHeartbeats;

final readonly class ArrayHorizonHeartbeats implements HorizonHeartbeats
{
    /**
     * @param  array<array-key, int>  $heartbeats
     */
    public function __construct(private array $heartbeats) {}

    public function all(): array
    {
        return $this->heartbeats;
    }
}
