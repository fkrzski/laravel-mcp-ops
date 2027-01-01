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
#[Description('Checks whether a deploy broke anything in this application: whether the new release answers, then the errors and the requests since the deploy against the same hours before it. It names only the tools you can call.')]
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
        $now = CarbonImmutable::now();
        // The fewest whole days back that end before the deploy, so both periods cover the same hours.
        $days = (int) $deployedAt->diffInDays($now) + 1;
        $until = $now->format('Y-m-d H:i');
        $before = "`from` {$deployedAt->subDays($days)->format('Y-m-d H:i')} and `until` {$now->subDays($days)->format('Y-m-d H:i')}";
        $steps = [];

        if ($this->toolAccess->sees(ToolEnum::Health)) {
            $steps[] = "Call `health`. `application.release` names the release that answered, when the application sets one, and `meta.processStartedAt` tells when its process started: a process started before {$since} still runs the code from before the deploy, so say so and weigh what follows with that in mind. `deploySteps` tells which files of the deploy, such as migrations, have not run: name each one in `pendingNames` as a likely cause of the errors that are new. Keep its `warnings` for the summary.";
        }

        if ($this->toolAccess->sees(ToolEnum::Exceptions)) {
            $steps[] = "Call `exceptions` with `from` {$since} and `until` {$until}, then again with {$before}. Both periods cover the same hours, so compare the `count` of each group. A group the second answer does not have came with the deploy, unless its `totalGroups` is higher than the groups it lists: then ask again with a higher `limit`.";
        }

        if ($this->toolAccess->sees(ToolEnum::Requests)) {
            $steps[] = "Call `requests` with `from` {$since} and `until` {$until}, then again with {$before}. Compare the p95 of each route, its share of 5xx and its number of requests.";
        }

        return Response::text((string) new PromptText(
            "Find out whether the deploy that finished at {$since} broke anything in this application, by comparing what happened since then with the same hours before it, and sum up what changed, the worst first.",
            $steps,
        ));
    }
}
