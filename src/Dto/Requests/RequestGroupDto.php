<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Requests;

use Fkrzski\LaravelMcpOps\Enums\Requests\UnroutedGroupEnum;

/**
 * The requests of one route and method, or of one of the two groups of the requests no route takes.
 */
final readonly class RequestGroupDto
{
    /**
     * @param  string|null  $method  Null for the requests no route takes, which hold every method.
     * @param  string|null  $route  The URI of the route as route:list writes it, e.g. users/{user}; null for the requests no route takes.
     * @param  string|null  $name  The name of the route; null without one.
     * @param  UnroutedGroupEnum|null  $unrouted  Which group of the requests no route takes; null for a route.
     * @param  int  $requests  Every request of the group, whatever its status.
     * @param  array{'2xx': int, '3xx': int, '4xx': int, '5xx': int}  $statuses  The requests by the class of their status; other statuses only count in requests.
     * @param  array<int, int>  $errorStatuses  The requests from status 400 by their exact status, lowest first; a status without any is left out.
     * @param  float|null  $p50Ms  The time the server took to answer half of the requests the log gives a time for in, in milliseconds by the nearest rank; null when it gives none.
     * @param  float|null  $p95Ms  The time it took to answer 95% of them in.
     * @param  float|null  $maxMs  The time of the slowest one.
     * @param  int|null  $p50Bytes  The size of the response body half of the requests the log gives a size for stay within, in bytes by the nearest rank; null when it gives none.
     * @param  int|null  $maxBytes  The size of the largest one.
     */
    public function __construct(
        public ?string $method,
        public ?string $route,
        public ?string $name,
        public ?UnroutedGroupEnum $unrouted,
        public int $requests,
        public array $statuses,
        public array $errorStatuses,
        public ?float $p50Ms,
        public ?float $p95Ms,
        public ?float $maxMs,
        public ?int $p50Bytes,
        public ?int $maxBytes,
    ) {}
}
