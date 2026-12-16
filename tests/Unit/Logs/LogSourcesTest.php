<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogRotationEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;

mutates(LogSources::class);

it('keeps the sources in their configured order', function (): void {
    $sources = LogSources::fromConfig([
        'server' => ['format' => 'access', 'path' => '/var/log/server.log', 'backups' => 5],
        'laravel' => ['format' => 'monolog', 'path' => '/var/log/laravel.log', 'rotation' => 'daily'],
        'cron' => ['format' => 'console', 'path' => '/var/log/cron.log'],
    ]);

    expect(array_column($sources->all(), 'name'))->toBe(['server', 'laravel', 'cron'])
        ->and($sources->all()[1])->toEqual(new LogSource('laravel', LogFormatEnum::Monolog, '/var/log/laravel.log', LogRotationEnum::Daily));
});

it('names a source keyed by a number', function (): void {
    expect(LogSources::fromConfig([['format' => 'console', 'path' => '/var/log/app.log']])->all()[0]->name)->toBe('0');
});

it('says what is wrong with the sources', function (array $config, string $message): void {
    expect(static fn (): LogSources => LogSources::fromConfig($config))->toThrow(InvalidLogConfigException::class, $message);
})->with([
    'none' => [[], 'mcp-ops.sources needs at least one log source.'],
    'a path instead of an array' => [['laravel' => '/var/log/laravel.log'], 'mcp-ops.sources.laravel must be an array with a format and a path.'],
]);
