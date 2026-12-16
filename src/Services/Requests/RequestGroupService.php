<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Requests;

use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\LogPeriodMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Requests\RequestGroupDto;
use Fkrzski\LaravelMcpOps\Dto\Requests\RequestGroupsDto;
use Fkrzski\LaravelMcpOps\Dto\Requests\RequestQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\ReadStepEnum;
use Fkrzski\LaravelMcpOps\Enums\Requests\RequestSortEnum;
use Fkrzski\LaravelMcpOps\Enums\Requests\UnroutedGroupEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Logs\LogReaderService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;

/**
 * Groups the requests of an access log over a period by the route of the application that takes them, for the requests MCP tool.
 */
final readonly class RequestGroupService
{
    /** Filled with the MB counting reads at most; one literal, so no sentence of it can go missing. */
    private const string NOTE = 'Requests of the period the web server logged, one group per route of this application and request method. The router matches a request by its method and path alone, so a route limited to a domain or to HTTPS never takes one. The requests no route takes are split by status: unrouted below_400 holds mostly the files of public/, which the web server serves without PHP, and from_400 mostly the 404 and 405 of paths that do not exist, such as scanners probe. statuses counts the requests by the class of their status; any other status, such as 101, only counts in requests. errorStatuses counts the ones from 400 by their exact status, so a 500 stands apart from a 502 or 504. p50Ms, p95Ms and maxMs are the times the web server took to answer, in milliseconds, over the requests the log gives a time for, p50 and p95 by the nearest rank, and null when it gives none. p50Bytes and maxBytes are the sizes of the response bodies, in bytes, over the requests the log gives a size for, and null when it gives none. Days are those of the time each request was logged, in the timezone of this application. Groups that tie keep the one requested last first. No address, header or query string of a request leaves the application: a group names only its method and the URI and name of its route. Counting reads the whole period but stops after %s of log: then meta.incomplete is true and the numbers leave out everything older than meta.readBackTo, so ask for fewer days.';

    private const array NO_STATUSES = ['2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0];

    public function __construct(
        private LogReaderService $logReaderService,
        private LogRedactionService $logRedactionService,
        private LogLimits $limits,
        private Router $router,
    ) {}

    /**
     * @throws UnreadableLogException
     */
    public function groups(RequestQueryDto $query): RequestGroupsDto
    {
        $routesByMethod = $this->routesByMethod();

        /** @var array<string, Route|null> $routes The route of each method and URI read, as the same ones come back thousands of times. */
        $routes = [];

        /** @var array<string, array{method: string|null, route: Route|null, unrouted: UnroutedGroupEnum|null, requests: int, statuses: array{'2xx': int, '3xx': int, '4xx': int, '5xx': int}, errorStatuses: array<int, int>, durations: list<float>, sizes: list<int>}> $groups */
        $groups = [];

        $read = $this->logReaderService->read($query->source, $query->period, null, function (HandledRequestDto $request) use ($routesByMethod, &$routes, &$groups): ReadStepEnum {
            $target = "{$request->method} {$request->uri}";
            $route = array_key_exists($target, $routes) ? $routes[$target] : ($routes[$target] = $this->route($routesByMethod, $request));
            [$key, $newGroup] = $this->newGroup($request, $route);
            $groups[$key] ??= $newGroup;
            $groups[$key]['requests']++;

            if ($request->duration !== null) {
                $groups[$key]['durations'][] = $request->duration;
            }

            if ($request->size !== null) {
                $groups[$key]['sizes'][] = $request->size;
            }

            $statusClass = intdiv($request->status, 100).'xx';

            if (isset($groups[$key]['statuses'][$statusClass])) {
                $groups[$key]['statuses'][$statusClass]++;
            }

            if ($request->status >= 400) {
                $groups[$key]['errorStatuses'][$request->status] = ($groups[$key]['errorStatuses'][$request->status] ?? 0) + 1;
            }

            return ReadStepEnum::Continue;
        });

        $result = array_map($this->group(...), $groups);

        // Records come newest first, so the groups already are in the order of their newest request; usort() is stable.
        usort($result, static fn (RequestGroupDto $first, RequestGroupDto $second): int => match ($query->sort) {
            RequestSortEnum::P95 => $second->p95Ms <=> $first->p95Ms,
            RequestSortEnum::Count => $second->requests <=> $first->requests,
            RequestSortEnum::Errors => $second->statuses['5xx'] <=> $first->statuses['5xx'],
        });

        return new RequestGroupsDto(
            meta: new LogPeriodMetaDto(
                ...$this->logRedactionService->maskMeta(),
                source: $read->source,
                from: $read->from,
                until: $read->until,
                oldestDay: $read->oldestDay,
                incomplete: $read->incomplete,
                readBackTo: $read->readBackTo,
            ),
            groups: array_slice($result, 0, $query->limit),
            totalGroups: count($result),
            note: sprintf(self::NOTE, $this->limits->scanBudget()),
        );
    }

    /**
     * The routes of each method in the order the router tries them, the fallback ones after every other one, each with the literal start of its URI.
     *
     * @return array<string, list<array{string, Route}>>
     */
    private function routesByMethod(): array
    {
        /** @var array<string, array<string, Route>> $routes By method, then by the domain and URI of each route. */
        $routes = $this->router->getRoutes()->getRoutesByMethod();

        return array_map(static function (array $routes): array {
            // usort() is stable, so the routes keep the order they were defined in.
            usort($routes, static fn (Route $first, Route $second): int => $first->isFallback <=> $second->isFallback);

            // Every path a route takes starts with the text of its URI before the first parameter, though not with the slash before an optional one.
            return array_map(static fn (Route $route): array => [Str::start(rtrim(Str::before($route->uri(), '{'), '/'), '/'), $route], $routes);
        }, $routes);
    }

    /**
     * The route that takes the request, found as the router finds it but without binding the route to it, as that route can be the very one serving this call.
     *
     * @param  array<string, list<array{string, Route}>>  $routesByMethod
     */
    private function route(array $routesByMethod, HandledRequestDto $handled): ?Route
    {
        try {
            $request = Request::create($handled->uri, $handled->method);
            // As the router reads the path it matches the routes against.
            $path = rawurldecode($request->getPathInfo());

            // A route whose URI starts otherwise is passed over without running the validators of the router, which most of the time goes to them.
            foreach ($routesByMethod[$handled->method] ?? [] as [$start, $route]) {
                if (str_starts_with($path, $start) && $route->matches($request)) {
                    return $route;
                }
            }
        } catch (RequestExceptionInterface) {
            // A URI no request can be built from, such as scanners send, reaches no route either.
        }

        return null;
    }

    /**
     * The key of the group of the request, and the group as the request starts it: one per route and method, and two for the requests no route takes.
     *
     * @return array{string, array{method: string|null, route: Route|null, unrouted: UnroutedGroupEnum|null, requests: int, statuses: array{'2xx': int, '3xx': int, '4xx': int, '5xx': int}, errorStatuses: array<int, int>, durations: list<float>, sizes: list<int>}}
     */
    private function newGroup(HandledRequestDto $request, ?Route $route): array
    {
        if ($route instanceof Route) {
            return ["{$request->method} {$route->uri()}", ['method' => $request->method, 'route' => $route, 'unrouted' => null, 'requests' => 0, 'statuses' => self::NO_STATUSES, 'errorStatuses' => [], 'durations' => [], 'sizes' => []]];
        }

        $unrouted = UnroutedGroupEnum::of($request->status);

        return [$unrouted->value, ['method' => null, 'route' => null, 'unrouted' => $unrouted, 'requests' => 0, 'statuses' => self::NO_STATUSES, 'errorStatuses' => [], 'durations' => [], 'sizes' => []]];
    }

    /**
     * @param  array{method: string|null, route: Route|null, unrouted: UnroutedGroupEnum|null, requests: int, statuses: array{'2xx': int, '3xx': int, '4xx': int, '5xx': int}, errorStatuses: array<int, int>, durations: list<float>, sizes: list<int>}  $group
     */
    private function group(array $group): RequestGroupDto
    {
        $durations = $group['durations'];
        sort($durations);
        $errorStatuses = $group['errorStatuses'];
        ksort($errorStatuses);
        $sizes = $group['sizes'];
        sort($sizes);

        return new RequestGroupDto(
            method: $group['method'],
            route: $group['route']?->uri(),
            name: $group['route']?->getName(),
            unrouted: $group['unrouted'],
            requests: $group['requests'],
            statuses: $group['statuses'],
            errorStatuses: $errorStatuses,
            p50Ms: $durations === [] ? null : $this->milliseconds($this->nearestRank($durations, 50)),
            p95Ms: $durations === [] ? null : $this->milliseconds($this->nearestRank($durations, 95)),
            // The 100th percentile by the nearest rank is the slowest request, and the largest response.
            maxMs: $durations === [] ? null : $this->milliseconds($this->nearestRank($durations, 100)),
            p50Bytes: $sizes === [] ? null : $this->nearestRank($sizes, 50),
            maxBytes: $sizes === [] ? null : $this->nearestRank($sizes, 100),
        );
    }

    /**
     * The value at the percentile by the nearest rank.
     *
     * @template TValue of int|float
     *
     * @param  list<TValue>  $sorted  Lowest first, at least one.
     * @return TValue
     */
    private function nearestRank(array $sorted, int $percentile): int|float
    {
        return $sorted[$this->rank($percentile, count($sorted)) - 1];
    }

    /**
     * The rank of the percentile among count values, counted from 1.
     */
    private function rank(int $percentile, int $count): int
    {
        return (int) ceil($percentile * $count / 100);
    }

    private function milliseconds(float $seconds): float
    {
        return round($seconds * 1000, 1);
    }
}
