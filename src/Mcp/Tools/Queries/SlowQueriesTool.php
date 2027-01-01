<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Mcp\Tools\Queries;

use Fkrzski\LaravelMcpOps\Dto\Queries\SlowQueryQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Queries\QuerySortEnum;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogPeriodException;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\UnreadableLogException;
use Fkrzski\LaravelMcpOps\Services\Queries\QueryGroupService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Queries\SlowQueryConfig;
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

#[Name(ToolEnum::SlowQueries->value)]
#[Description('Groups the slow queries of this application over a period by their SQL, from the records of its slow query recorder: for each connection and SQL, how many queries were slow, per day and, within a single day, per hour, their total time, their p50, p95 and slowest times, and the five places in the application and the five requests, jobs or commands that ran the most of them. Start here to find the queries that load the database most, then read the requests or the errors of the same period. The SQL holds ? for its values, which never reach the records.')]
#[IsReadOnly]
#[IsIdempotent]
final class SlowQueriesTool extends Tool
{
    public function __construct(
        private readonly SlowQueryConfig $config,
        private readonly LogLimits $limits,
    ) {}

    public function shouldRegister(ToolAccess $toolAccess): bool
    {
        return $toolAccess->allows(ToolEnum::SlowQueries, sourceAvailable: $this->config->source !== null);
    }

    public function handle(Request $request, QueryGroupService $queryGroupService): Response
    {
        // Every argument is optional, and none of these rules applies to an argument left out.
        $request->validate([
            ...LogPeriod::rules(),
            'sort' => [Rule::enum(QuerySortEnum::class)],
            'limit' => ['integer', 'min:1', 'max:'.$this->limits->maxGroups],
        ], LogPeriod::MESSAGES);

        try {
            $groups = $queryGroupService->groups(new SlowQueryQueryDto(
                period: LogPeriod::fromInput($request->string('from')->value(), $request->string('until')->value()),
                sort: QuerySortEnum::from($request->string('sort', QuerySortEnum::Total->value)->value()),
                limit: $request->integer('limit', $this->limits->defaultGroups),
            ));
        } catch (InvalidLogConfigException|InvalidLogPeriodException|UnreadableLogException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::json($groups);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()
                ->description('Start of the period to count: '.LogPeriod::forms().'. Defaults to the start of the day of until. A period within one day also counts each group per hour in perHour. meta.oldestDay tells the oldest day the log still holds.'),
            'until' => $schema->string()
                ->description('End of the period, in the same forms, counting all of the day, minute or second it names. Defaults to today. When meta.incomplete is true, pass meta.readBackTo here to read on.'),
            'sort' => $schema->string()
                ->enum(array_column(QuerySortEnum::cases(), 'value'))
                ->description('total lists the groups whose queries took the most time together first, count the most frequent, p95 the slowest.')
                ->default(QuerySortEnum::Total->value),
            'limit' => $schema->integer()
                ->min(1)
                ->max($this->limits->maxGroups)
                ->description('Most groups to list; totalGroups tells how many the period holds. Counting stops after reading '.$this->limits->scanBudget().' of log, and meta.incomplete then says so.')
                ->default($this->limits->defaultGroups),
        ];
    }
}
