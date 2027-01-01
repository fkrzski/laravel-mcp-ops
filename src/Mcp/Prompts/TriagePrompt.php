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

#[Name('triage')]
#[Title('Triage')]
#[Description('Walks through what is wrong with this application on one day: the warnings of health, the errors of that day and the day before with their entries, the failed jobs and the late scheduled tasks. It names only the tools you can call.')]
final class TriagePrompt extends Prompt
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
            new Argument('day', 'The day to look at, Y-m-d. Defaults to today.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate([
            'day' => ['date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        $date = $request->date('day')?->toImmutable() ?? CarbonImmutable::today();
        $day = $date->toDateString();
        $dayBefore = $date->subDay()->toDateString();
        $seesExceptions = $this->toolAccess->sees(ToolEnum::Exceptions);
        $steps = [];

        if ($this->toolAccess->sees(ToolEnum::Health)) {
            $steps[] = 'Call `health` for the state right now and read its `warnings` first: each one names something that needs attention. A part that could not be read carries `error` instead.';
        }

        if ($seesExceptions) {
            $steps[] = "Call `exceptions` with `from` {$dayBefore} and `until` {$day}. It groups the errors of both days, the most frequent first, with how often each happened per day: look for the groups that grew on {$day} or that {$dayBefore} did not have.";
        }

        if ($this->toolAccess->sees(ToolEnum::LogEntries)) {
            $steps[] = $seesExceptions
                ? "Read the newest entries of the largest groups with `log-entries`, `from` {$dayBefore} and `until` {$day}, passing a distinctive part of their message as `phrase`."
                : "Read the errors of {$dayBefore} and {$day} with `log-entries`, `from` {$dayBefore}, `until` {$day} and `level` `error`.";
        }

        if ($this->toolAccess->sees(ToolEnum::FailedJobs)) {
            $steps[] = "Call `failed-jobs` with `from` {$dayBefore} and `until` {$day}. It groups the jobs that failed on both days, the most frequent first, with how often each failed per day: look for the groups that grew on {$day} or that {$dayBefore} did not have.";
        } elseif ($this->toolAccess->sees(ToolEnum::Queues)) {
            $steps[] = "Call `queues` with `view` `failed` and look for the jobs that failed on {$dayBefore} or {$day}.";
        }

        if ($this->toolAccess->sees(ToolEnum::Schedule)) {
            $steps[] = 'Call `schedule` and look for the tasks marked `late` or `never_seen`.';
        }

        return Response::text((string) new PromptText(
            "Find out what is wrong with this application on {$day}, step by step, and sum up what needs attention, the worst first.",
            $steps,
        ));
    }
}
