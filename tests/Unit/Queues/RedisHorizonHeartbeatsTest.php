<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Support\Queues\RedisHorizonHeartbeats;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Mockery\MockInterface;

mutates(RedisHorizonHeartbeats::class);

/**
 * @param  mixed  $scores  ZREVRANGEBYSCORE masters WITHSCORES as the Redis of Horizon answers it.
 */
function redisHorizonHeartbeats(mixed $scores): RedisHorizonHeartbeats
{
    /** @var Connection&MockInterface $connection */
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')->with('zrevrangebyscore', ['masters', '+inf', '-inf', ['withscores' => true]])->andReturn($scores);

    /** @var RedisFactory&MockInterface $redis */
    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')->with('horizon')->andReturn($connection);

    return new RedisHorizonHeartbeats($redis);
}

it('reads the time of the last heartbeat of each master supervisor, by its name', function (): void {
    expect(redisHorizonHeartbeats(['web-b' => 1793880000.0, 'web-a' => '1793879997'])->all())->toBe(['web-b' => 1793880000, 'web-a' => 1793879997]);
});

it('reads no heartbeat when Redis holds none', function (mixed $scores): void {
    expect(redisHorizonHeartbeats($scores)->all())->toBeEmpty();
})->with([
    'an empty set' => [[]],
    'no answer' => [false],
]);
