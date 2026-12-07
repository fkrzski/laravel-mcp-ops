<?php

declare(strict_types=1);

namespace Tests;

use Fkrzski\LaravelMcpOps\McpOpsServiceProvider;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleLoaderService;
use Illuminate\Testing\PendingCommand;
use Laravel\Mcp\Server\McpServiceProvider;
use LogicException;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * The tasks of the scheduler stay loaded for the whole process, and every test defines its own.
     */
    protected function setUp(): void
    {
        parent::setUp();

        ScheduleLoaderService::flush();
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            McpServiceProvider::class,
            McpOpsServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /**
     * `artisan()` widens to `PendingCommand|int` once console output is no longer mocked.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function pendingCommand(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);

        if (! $pending instanceof PendingCommand) {
            throw new LogicException('Console output is not mocked, so '.$command.' cannot be asserted on.');
        }

        return $pending;
    }
}
