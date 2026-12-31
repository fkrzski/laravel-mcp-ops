<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Logs\ToolLogSources;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;

mutates(ToolLogSources::class, ToolEnum::class);

/**
 * @return ToolLogSources<LogFormatEnum>
 */
function toolLogSources(ToolEnum $tool): ToolLogSources
{
    return LogSources::fromConfig([
        'server' => ['format' => 'caddy', 'path' => '/var/log/server.log'],
        'horizon' => ['format' => 'console', 'path' => '/var/log/horizon.log'],
        'laravel' => ['format' => 'monolog', 'path' => '/var/log/laravel.log'],
        'cron' => ['format' => 'console', 'path' => '/var/log/cron.log', 'backups' => 2],
        'audit' => ['format' => 'monolog', 'path' => '/var/log/audit.log'],
        'proxy' => ['format' => 'caddy', 'path' => '/var/log/proxy.log'],
        'edge' => ['format' => 'combined', 'path' => '/var/log/nginx/access.log'],
    ])->for($tool);
}

it('offers a tool the sources in its formats, in their configured order, the first by default', function (ToolEnum $tool, array $names): void {
    $sources = toolLogSources($tool);

    expect($sources->names())->toBe($names)
        ->and($sources->default()->name)->toBe($names[0]);
})->with([
    'log-entries, which leaves the access logs out' => [ToolEnum::LogEntries, ['horizon', 'laravel', 'cron', 'audit']],
    'exceptions' => [ToolEnum::Exceptions, ['laravel', 'audit']],
    'requests' => [ToolEnum::Requests, ['server', 'proxy', 'edge']],
    'schedule' => [ToolEnum::Schedule, ['horizon', 'laravel', 'cron', 'audit']],
]);

it('offers no source to a tool that reads no log', function (ToolEnum $tool): void {
    expect(toolLogSources($tool)->names())->toBeEmpty();
})->with([
    'health' => ToolEnum::Health,
    'queues' => ToolEnum::Queues,
]);

it('names the sources of a tool whose entries carry a level', function (): void {
    expect(toolLogSources(ToolEnum::LogEntries)->namesWithLevels())->toBe(['laravel', 'audit']);
});

it('resolves a source of the tool by its name', function (): void {
    expect(toolLogSources(ToolEnum::Schedule)->resolve('cron'))->toEqual(new LogSource('cron', LogFormatEnum::Console, '/var/log/cron.log', backups: 2));
});

it('refuses a source the tool does not read', function (ToolEnum $tool, string $name, string $message): void {
    expect(static fn (): LogSource => toolLogSources($tool)->resolve($name))->toThrow(InvalidLogConfigException::class, $message);
})->with([
    'in another format' => [ToolEnum::LogEntries, 'server', 'mcp-ops.sources holds no server source in the monolog or console format, which log-entries reads.'],
    'unknown' => [ToolEnum::Schedule, 'nginx', 'mcp-ops.sources holds no nginx source in the monolog or console format, which schedule reads.'],
]);

it('has no default while no source is in a format the tool reads', function (): void {
    $sources = LogSources::fromConfig(['server' => ['format' => 'caddy', 'path' => '/var/log/server.log']])->for(ToolEnum::Exceptions);

    expect($sources->names())->toBeEmpty()
        ->and(static fn (): LogSource => $sources->default())->toThrow(InvalidLogConfigException::class, 'mcp-ops.sources holds no source in the monolog format, which exceptions reads.');
});
