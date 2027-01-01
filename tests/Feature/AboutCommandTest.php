<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Console\AboutSection;
use Illuminate\Support\Composer;
use Illuminate\Support\Facades\Artisan;

mutates(AboutSection::class);

// `about` shells out to `composer -V` on every call.
beforeEach(function (): void {
    app()->instance('composer', Mockery::mock(Composer::class, ['getVersion' => '2.8.0']));
});

/**
 * @return array<string, string>
 */
function mcpOpsAboutSection(): array
{
    Artisan::call('about', ['--json' => true]);

    /** @var array<string, array<string, string>> $output */
    $output = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    return $output['mcp_ops'] ?? [];
}

it('renders the section under its own heading', function (): void {
    Artisan::call('about', ['--only' => 'mcp_ops']);

    expect(Artisan::output())
        ->toContain('Mcp Ops')
        ->toContain('Log sources')
        ->not->toContain('Application Name');
});

it('shows the default config', function (): void {
    expect(mcpOpsAboutSection())->toBe([
        'tools' => 'log-entries, exceptions, schedule, health, queues, requests, slow-queries, failed-jobs',
        'ability' => 'none',
        'log_sources' => 'laravel (monolog, 0 backups)',
        'schedule_source' => 'none',
        'schedule_runs' => 'off',
        'deploy_steps' => 'migrations',
        'masks' => 'secrets, emails, ip_addresses, user_ids, sql_values, call_arguments',
        'slow_queries' => 'off',
    ]);
});

it('shows the ability, the sources and the masks configured', function (): void {
    config([
        'mcp-ops.ability' => 'read-logs',
        'mcp-ops.sources' => [
            'laravel' => ['format' => 'monolog', 'path' => '/var/log/laravel.log', 'rotation' => 'daily'],
            'horizon' => ['format' => 'console', 'path' => '/var/log/horizon.log', 'backups' => 5],
            'server' => ['format' => 'caddy', 'path' => '/var/log/server.log', 'backups' => 5],
            'edge' => ['format' => 'caddy', 'path' => '/var/log/caddy.log', 'rotation' => 'caddy'],
        ],
        'mcp-ops.schedule.source' => 'horizon',
        'mcp-ops.health.deploy_steps.operations' => ['table' => 'operations', 'column' => 'operation', 'paths' => ['/app/operations']],
        'mcp-ops.masks' => ['emails' => false, 'ip_addresses' => false, 'user_ids' => false, 'sql_values' => false, 'call_arguments' => false],
        'mcp-ops.custom_masks' => ['~a~' => 'b'],
    ]);

    expect(mcpOpsAboutSection())->toBe([
        'tools' => 'log-entries, exceptions, schedule, health, queues, requests, slow-queries, failed-jobs',
        'ability' => 'read-logs',
        'log_sources' => 'laravel (monolog, daily), horizon (console, 5 backups), server (caddy, 5 backups), edge (caddy, caddy)',
        'schedule_source' => 'horizon',
        'schedule_runs' => 'off',
        'deploy_steps' => 'migrations, operations',
        'masks' => 'secrets, 1 custom',
        'slow_queries' => 'off',
    ]);
});

it('marks a tool switched off', function (): void {
    config(['mcp-ops.tools.log-entries' => false]);

    expect(mcpOpsAboutSection()['tools'])->toBe('log-entries (off), exceptions, schedule, health, queues, requests, slow-queries, failed-jobs');
});

it('says when no deploy step is read', function (): void {
    config(['mcp-ops.health.deploy_steps' => []]);

    expect(mcpOpsAboutSection()['deploy_steps'])->toBe('none');
});

it('says when no mask applies', function (): void {
    config(['mcp-ops.masks' => array_fill_keys(['secrets', 'emails', 'ip_addresses', 'user_ids', 'sql_values', 'call_arguments'], false)]);

    expect(mcpOpsAboutSection()['masks'])->toBe('none');
});

it('shows the threshold and the file of slow queries once they are recorded', function (): void {
    config(['mcp-ops.slow_queries' => ['record' => true, 'threshold_ms' => 1000, 'channel' => null]]);

    expect(mcpOpsAboutSection()['slow_queries'])->toBe('over 1000 ms, to slow-queries.log');
});

it('names the channel slow queries are recorded to', function (): void {
    config(['mcp-ops.slow_queries' => ['record' => true, 'threshold_ms' => 250, 'channel' => 'stack']]);

    expect(mcpOpsAboutSection()['slow_queries'])->toBe('over 250 ms, to the stack channel');
});

it('shows where the runs of the tasks are recorded once they are', function (?string $channel, string $shown): void {
    config(['mcp-ops.schedule' => ['record' => true, 'channel' => $channel]]);

    expect(mcpOpsAboutSection()['schedule_runs'])->toBe($shown);
})->with([
    'a file of their own' => [null, 'to schedule-runs.log'],
    'a channel' => ['stack', 'to the stack channel'],
]);
