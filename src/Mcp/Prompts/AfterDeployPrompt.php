<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Mcp\Prompts;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Support\ToolAccess;
use Fkrzski\LaravelMcpOps\ValueObjects\Prompts\PromptText;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('after-deploy')]
#[Title('After deploy')]
#[Description('Checks whether a deploy broke anything in this application: whether the new release answers, then the errors and the requests since the deploy against the day before, as rates rather than raw counts. It names only the tools you can call.')]
final class AfterDeployPrompt extends Prompt
{
    public function __construct(
        private readonly ToolAccess $toolAccess,
    ) {}

    public function shouldRegister(): bool
    {
        return $this->toolAccess->sees(ToolEnum::Health) || $this->toolAccess->sees(ToolEnum::Exceptions);
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('since', 'When the deploy finished, Y-m-d H:i in '.CarbonImmutable::now()->tzName.', the time zone of the logs.', required: true),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate([
            'since' => ['required', 'date_format:Y-m-d H:i', 'before_or_equal:now'],
        ]);

        $since = $request->string('since')->value();
        $deployedAt = CarbonImmutable::parse($since);
        $deployDay = $deployedAt->toDateString();
        $dayBefore = $deployedAt->subDay()->toDateString();
        $today = CarbonImmutable::today()->toDateString();
        $steps = [];

        if ($this->toolAccess->sees(ToolEnum::Health)) {
            $steps[] = "Call `health`. `application.release` names the release that answered, when the application sets one, and `meta.processStartedAt` tells when its process started: a process started before {$since} still runs the code from before the deploy, so say so and weigh what follows with that in mind. `deploySteps` tells which files of the deploy, such as migrations, have not run: name each one in `pendingNames` as a likely cause of the errors that are new. Keep its `warnings` for the summary.";
        }

        if ($this->toolAccess->sees(ToolEnum::Exceptions)) {
            $laterDays = $deployDay === $today
                ? ''
                : " Then call it with `from` {$deployedAt->addDay()->toDateString()} and `until` {$today} and compare the count of each day in `perDay` with {$dayBefore}, keeping in mind that today is not over.";

            $steps[] = "Call `exceptions` with `from` and `until` {$deployDay}, then again with `from` and `until` {$dayBefore}. Compare rates, not raw counts: compare `perHour` of {$deployDay} from hour {$deployedAt->format('H')} on with the same hours of {$dayBefore}, hour by hour. A group missing from {$dayBefore} whose `firstSeen` is at or after {$since} came with the deploy.".$laterDays;
        }

        if ($this->toolAccess->sees(ToolEnum::Requests)) {
            $steps[] = "Call `requests` with `from` {$deployDay} and `until` {$today}, then again with `from` and `until` {$dayBefore}. It counts whole days, so {$deployDay} mixes in the hours before the deploy: compare the p95 of each route and its share of 5xx in its requests, never the number of requests.";
        }

        return Response::text((string) new PromptText(
            "Find out whether the deploy that finished at {$since} broke anything in this application, by comparing what happened since then with the day before, and sum up what changed, the worst first.",
            $steps,
        ));
    }
}
