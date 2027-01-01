<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Mcp\Tools\Requests;

use Fkrzski\LaravelMcpOps\Dto\Requests\RequestQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Requests\RequestSortEnum;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Requests\RequestGroupService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\ToolAccess;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name(ToolEnum::Requests->value)]
#[Description('Groups the requests the web server of this application answered over a period by the route that took them, from its access log: for each route and method, how many requests it got, how many ended in 2xx, 3xx, 4xx and 5xx and in each exact status from 400, how long they took at p50, p95 and the slowest, and how large their responses were at p50 and the largest. The requests no route takes come in two groups, below and from status 400. Start here to find slow routes and server errors, then read the errors of the same period with exceptions. It never returns the addresses, headers or query strings of the requests.')]
#[IsReadOnly]
#[IsIdempotent]
final class RequestsTool extends Tool
{
    public function __construct(
        private readonly LogSources $sources,
        private readonly LogLimits $limits,
    ) {}

    public function shouldRegister(ToolAccess $toolAccess): bool
    {
        return $toolAccess->allows(ToolEnum::Requests, sourceAvailable: $this->sources->for(ToolEnum::Requests)->names() !== []);
    }

    public function handle(Request $request, RequestGroupService $requestGroupService): Response
    {
        $sources = $this->sources->for(ToolEnum::Requests);

        // Every argument is optional, and none of these rules applies to an argument left out.
        $request->validate([
            'source' => [Rule::in($sources->names())],
            ...LogPeriod::rules(),
            'sort' => [Rule::enum(RequestSortEnum::class)],
            'limit' => ['integer', 'min:1', 'max:'.$this->limits->maxRoutes],
        ], LogPeriod::MESSAGES);

        try {
            $groups = $requestGroupService->groups(new RequestQueryDto(
                source: $sources->resolve($request->string('source', $sources->default()->name)->value()),
                period: LogPeriod::fromInput($request->string('from')->value(), $request->string('until')->value()),
                sort: RequestSortEnum::from($request->string('sort', RequestSortEnum::P95->value)->value()),
                limit: $request->integer('limit', $this->limits->defaultRoutes),
            ));
        } catch (InvalidLogPeriodException|UnreadableLogException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::json($groups);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $sources = $this->sources->for(ToolEnum::Requests);

        return [
            'source' => $schema->string()
                ->enum($sources->names())
                ->description('Which access log to read.')
                ->default($sources->default()->name),
            'from' => $schema->string()
                ->description('Start of the period to count: '.LogPeriod::forms().'. Defaults to the start of the day of until. meta.oldestDay tells the oldest day the log still holds.'),
            'until' => $schema->string()
                ->description('End of the period, in the same forms, counting all of the day, minute or second it names. Defaults to today. When meta.incomplete is true, pass meta.readBackTo here to read on.'),
            'sort' => $schema->string()
                ->enum(array_column(RequestSortEnum::cases(), 'value'))
                ->description('p95 lists the slowest groups first, count the busiest, errors the ones with the most 5xx.')
                ->default(RequestSortEnum::P95->value),
            'limit' => $schema->integer()
                ->min(1)
                ->max($this->limits->maxRoutes)
                ->description('Most groups to list; totalGroups tells how many the period holds. Counting stops after reading '.$this->limits->scanBudget().' of log, and meta.incomplete then says so.')
                ->default($this->limits->defaultRoutes),
        ];
    }
}
