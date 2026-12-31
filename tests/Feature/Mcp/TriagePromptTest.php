<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Prompts\TriagePrompt;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\ValueObjects\Prompts\PromptText;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;

mutates(TriagePrompt::class, PromptText::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00'));
    showEveryTool();
});

it('walks through every tool the user sees, in order, without naming any application', function (): void {
    expect(promptText(app(TriagePrompt::class), ['day' => '2026-11-03']))->toMatchSnapshot();
});

it('looks at today and the day before by default', function (): void {
    OpsServer::prompt(TriagePrompt::class)
        ->assertOk()
        ->assertSee(['what is wrong with this application on 2026-11-05', 'Call `exceptions` with `from` 2026-11-04 and `until` 2026-11-05.']);
});

it('leaves out the tools the user does not see and numbers the rest', function (string $tool, string $see): void {
    config(['mcp-ops.tools.'.$tool => false]);

    OpsServer::prompt(TriagePrompt::class)
        ->assertOk()
        ->assertSee($see)
        ->assertDontSee('`'.$tool.'`');
})->with([
    'health' => ['health', '1. Call `exceptions`'],
    'exceptions' => ['exceptions', '2. Read the errors of 2026-11-04 and 2026-11-05 with `log-entries`, `from` 2026-11-04, `until` 2026-11-05 and `level` `error`.'],
    'log-entries' => ['log-entries', '3. Call `failed-jobs`'],
    'failed-jobs' => ['failed-jobs', '4. Call `queues` with `view` `failed` and look for the jobs that failed on 2026-11-04 or 2026-11-05.'],
    'queues' => ['queues', '4. Call `failed-jobs`'],
    'schedule' => ['schedule', '4. Call `failed-jobs`'],
]);

it('reads the failed jobs of Laravel rather than those of Horizon', function (): void {
    OpsServer::prompt(TriagePrompt::class)
        ->assertSee('4. Call `failed-jobs` with `from` 2026-11-04 and `until` 2026-11-05.')
        ->assertDontSee('`queues`');
});

it('reads no failed jobs without a tool for them', function (): void {
    config(['mcp-ops.tools.failed-jobs' => false, 'mcp-ops.tools.queues' => false]);

    OpsServer::prompt(TriagePrompt::class)->assertSee('4. Call `schedule`');
});

it('is offered while the user sees health or exceptions', function (bool $health, bool $exceptions, bool $offered): void {
    config(['mcp-ops.tools.health' => $health, 'mcp-ops.tools.exceptions' => $exceptions]);

    if ($offered) {
        OpsServer::prompts()->assertRegistered(TriagePrompt::class);
    } else {
        OpsServer::prompts()->assertNotRegistered(TriagePrompt::class);
        OpsServer::prompt(TriagePrompt::class)->assertNotRegistered();
    }
})->with([
    'without health' => [false, true, true],
    'without exceptions' => [true, false, true],
    'without both' => [false, false, false],
]);

it('is offered only to a user with the configured ability', function (int $id, bool $offered): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    $prompts = OpsServer::actingAs(new GenericUser(['id' => $id]))->prompts();

    $offered ? $prompts->assertRegistered(TriagePrompt::class) : $prompts->assertNotRegistered(TriagePrompt::class);
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('refuses a day it cannot look at', function (string $day, string $error): void {
    OpsServer::prompt(TriagePrompt::class, ['day' => $day])->assertHasErrors([$error]);
})->with([
    'a time of day' => ['2026-11-04 10:00', 'The day field must match the format Y-m-d.'],
    'tomorrow' => ['2026-11-06', 'The day field must be a date before or equal to today.'],
]);

it('describes itself without naming any application', function (): void {
    expect(app(TriagePrompt::class)->toArray())->toMatchSnapshot();
});
