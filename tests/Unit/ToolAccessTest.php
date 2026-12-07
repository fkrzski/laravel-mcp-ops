<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Support\ToolAccess;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Server\Tool;

mutates(ToolAccess::class, ToolEnum::class);

it('allows a tool by default', function (): void {
    $toolAccess = app(ToolAccess::class);

    expect($toolAccess->isSwitchedOn(ToolEnum::LogEntries))->toBeTrue()
        ->and($toolAccess->allows(ToolEnum::LogEntries))->toBeTrue();
});

it('keeps a tool missing from an older published config on', function (): void {
    config(['mcp-ops.tools' => []]);

    expect(app(ToolAccess::class)->allows(ToolEnum::LogEntries))->toBeTrue();
});

it('hides a tool switched off', function (): void {
    config(['mcp-ops.tools.log-entries' => false]);

    $toolAccess = app(ToolAccess::class);

    expect($toolAccess->isSwitchedOn(ToolEnum::LogEntries))->toBeFalse()
        ->and($toolAccess->allows(ToolEnum::LogEntries))->toBeFalse();
});

it('hides a tool whose source is not there', function (): void {
    expect(app(ToolAccess::class)->allows(ToolEnum::LogEntries, sourceAvailable: false))->toBeFalse();
});

it('allows a tool only to a user with the configured ability', function (?int $id, bool $allowed): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    if ($id !== null) {
        $this->actingAs(new GenericUser(['id' => $id]));
    }

    expect(app(ToolAccess::class)->allows(ToolEnum::LogEntries))->toBe($allowed);
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
    'a guest' => [null, false],
]);

it('names the tool a client calls by each name', function (ToolEnum $tool): void {
    /** @var Tool $instance */
    $instance = app($tool->tool());

    expect($instance->name())->toBe($tool->value);
})->with(ToolEnum::cases());

it('sees a tool only where its own check lets the user', function (): void {
    $toolAccess = app(ToolAccess::class);

    expect($toolAccess->sees(ToolEnum::Health))->toBeTrue()
        ->and($toolAccess->allows(ToolEnum::Schedule))->toBeTrue()
        ->and($toolAccess->sees(ToolEnum::Schedule))->toBeFalse();

    config(['mcp-ops.tools.health' => false]);

    expect($toolAccess->sees(ToolEnum::Health))->toBeFalse();
});
