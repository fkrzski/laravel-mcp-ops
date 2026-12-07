<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Mcp\Tools\Health;

use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Services\Health\HealthService;
use Fkrzski\LaravelMcpOps\Support\ToolAccess;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name(ToolEnum::Health->value)]
#[Description('Tells the state of this application in one answer: its environment, release, debug and maintenance mode, Laravel and PHP versions, which caches are built and when the process that answered started; the free disk space and what its logs take; whether its cache stores answer and how fast, with memory, evictions and hit ratio of their Redis or Memcached servers; OPcache; and the jobs waiting in its queues. A part that cannot be read, such as a Redis server that is down, comes with an error while the others answer as usual. Start here to see whether the application and the services it relies on are up, and read warnings first.')]
#[IsReadOnly]
#[IsIdempotent]
final class HealthTool extends Tool
{
    /**
     * Switched off in mcp-ops.tools or without the ability set in mcp-ops.ability, the user neither sees the tool nor calls it.
     */
    public function shouldRegister(ToolAccess $toolAccess): bool
    {
        return $toolAccess->allows(ToolEnum::Health);
    }

    public function handle(HealthService $healthService): Response
    {
        return Response::json($healthService->health());
    }
}
