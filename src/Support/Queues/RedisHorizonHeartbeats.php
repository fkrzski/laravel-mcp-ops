<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Queues;

use Fkrzski\LaravelMcpOps\Contracts\Queues\HorizonHeartbeats;
use Illuminate\Contracts\Redis\Factory as RedisFactory;

/**
 * Reads the heartbeats from the sorted set masters, scored by the time of each one, in the Redis of Horizon.
 */
final readonly class RedisHorizonHeartbeats implements HorizonHeartbeats
{
    public function __construct(private RedisFactory $redis) {}

    public function all(): array
    {
        $scores = $this->redis->connection('horizon')->command('zrevrangebyscore', ['masters', '+inf', '-inf', ['withscores' => true]]);
        $heartbeats = [];

        // phpredis answers WITHSCORES with the scores as floats keyed by their members, and false when the command fails.
        foreach (is_array($scores) ? $scores : [] as $name => $score) {
            if (is_numeric($score)) {
                $heartbeats[$name] = (int) $score;
            }
        }

        return $heartbeats;
    }
}
