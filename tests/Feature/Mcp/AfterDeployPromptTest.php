<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Prompts\AfterDeployPrompt;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\ValueObjects\Prompts\PromptText;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;

mutates(AfterDeployPrompt::class, PromptText::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 16:00'));
    showEveryTool();
});

it('compares the hours since a deploy with the same hours before it, without naming any application', function (): void {
    expect(promptText(app(AfterDeployPrompt::class), ['since' => '2026-11-05 14:30']))->toMatchSnapshot();
});

it('moves the hours back by the fewest whole days that end before the deploy', function (string $since, string $from, string $until): void {
    OpsServer::prompt(AfterDeployPrompt::class, ['since' => $since])
        ->assertOk()
        ->assertSee([
            "Call `exceptions` with `from` {$since} and `until` 2026-11-05 16:00, then again with `from` {$from} and `until` {$until}.",
            "Call `requests` with `from` {$since} and `until` 2026-11-05 16:00, then again with `from` {$from} and `until` {$until}.",
        ]);
})->with([
    'a deploy this very minute' => ['2026-11-05 16:00', '2026-11-04 16:00', '2026-11-04 16:00'],
    'a deploy a minute less than a day ago' => ['2026-11-04 16:01', '2026-11-03 16:01', '2026-11-04 16:00'],
    'a deploy a day ago' => ['2026-11-04 16:00', '2026-11-02 16:00', '2026-11-03 16:00'],
    'a deploy of some days ago' => ['2026-11-03 09:15', '2026-10-31 09:15', '2026-11-02 16:00'],
]);

it('leaves out the tools the user does not see and numbers the rest', function (string $tool, string $see): void {
    config(['mcp-ops.tools.'.$tool => false]);

    OpsServer::prompt(AfterDeployPrompt::class, ['since' => '2026-11-05 14:30'])
        ->assertOk()
        ->assertSee($see)
        ->assertDontSee('`'.$tool.'`');
})->with([
    'health' => ['health', '1. Call `exceptions`'],
    'exceptions' => ['exceptions', '2. Call `requests`'],
    'requests' => ['requests', '2. Call `exceptions`'],
]);

it('is offered while the user sees health or exceptions', function (bool $health, bool $exceptions, bool $offered): void {
    config(['mcp-ops.tools.health' => $health, 'mcp-ops.tools.exceptions' => $exceptions]);

    if ($offered) {
        OpsServer::prompts()->assertRegistered(AfterDeployPrompt::class);
    } else {
        OpsServer::prompts()->assertNotRegistered(AfterDeployPrompt::class);
        OpsServer::prompt(AfterDeployPrompt::class, ['since' => '2026-11-05 14:30'])->assertNotRegistered();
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

    $offered ? $prompts->assertRegistered(AfterDeployPrompt::class) : $prompts->assertNotRegistered(AfterDeployPrompt::class);
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('refuses a deploy time it cannot compare', function (?string $since, string $error): void {
    OpsServer::prompt(AfterDeployPrompt::class, array_filter(['since' => $since]))->assertHasErrors([$error]);
})->with([
    'none' => [null, 'The since field is required.'],
    'a day without its time' => ['2026-11-05', 'The since field must match the format Y-m-d H:i.'],
    'a time still to come' => ['2026-11-05 16:01', 'The since field must be a date before or equal to now.'],
]);

it('describes itself without naming any application', function (): void {
    expect(app(AfterDeployPrompt::class)->toArray())->toMatchSnapshot();
});
