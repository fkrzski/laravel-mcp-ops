<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class ApplicationHealthDto
{
    /**
     * @param  string|null  $release  mcp-ops.health.release, masked; null without one.
     * @param  bool|null  $maintenance  Null when the maintenance driver failed to answer, such as a cache store that is down.
     * @param  bool  $viewsCached  view.compiled holds PHP files, as artisan about tells, since views carry no flag of their own.
     * @param  string|null  $error  The class of the exception the maintenance driver failed with.
     */
    public function __construct(
        public string $environment,
        public ?string $release,
        public bool $debug,
        public string $laravelVersion,
        public string $phpVersion,
        public ?bool $maintenance,
        public bool $configCached,
        public bool $routesCached,
        public bool $eventsCached,
        public bool $viewsCached,
        public ?string $error,
    ) {}
}
