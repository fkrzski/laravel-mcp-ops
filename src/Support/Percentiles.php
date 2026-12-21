<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support;

final readonly class Percentiles
{
    /**
     * The value at the percentile by the nearest rank.
     *
     * @template TValue of int|float
     *
     * @param  list<TValue>  $sorted  Lowest first, at least one.
     * @return TValue
     */
    public static function nearestRank(array $sorted, int $percentile): int|float
    {
        return $sorted[self::rank($percentile, count($sorted)) - 1];
    }

    private static function rank(int $percentile, int $count): int
    {
        return (int) ceil($percentile * $count / 100);
    }
}
