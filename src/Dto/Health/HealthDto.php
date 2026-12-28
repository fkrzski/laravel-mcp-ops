<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class HealthDto
{
    /**
     * @param  list<string>  $warnings  What needs attention, such as debug mode on in production.
     * @param  list<CacheStoreHealthDto>  $cache  In the order of mcp-ops.health.cache_stores.
     * @param  list<QueueHealthDto>  $queues  In the order of mcp-ops.health.queues.
     * @param  list<DeployStepHealthDto>  $deploySteps  In the order of mcp-ops.health.deploy_steps.
     */
    public function __construct(
        public HealthMetaDto $meta,
        public array $warnings,
        public ApplicationHealthDto $application,
        public DiskHealthDto $disk,
        public array $cache,
        public OpcacheHealthDto $opcache,
        public array $queues,
        public array $deploySteps,
        public string $note,
    ) {}
}
