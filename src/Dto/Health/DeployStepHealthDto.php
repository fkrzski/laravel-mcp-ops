<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class DeployStepHealthDto
{
    /**
     * All but the step is null when reading it failed.
     *
     * @param  string  $step  Its name in mcp-ops.health.deploy_steps.
     * @param  int|null  $pending  Files that have not run and will on the next deploy.
     * @param  list<string>|null  $pendingNames  The first of them by name, as the table of the step would record them.
     * @param  int|null  $skipped  Files whose shouldRun() is false.
     * @param  int|null  $everyRun  Files whose shouldOnce() is false, which run on every deploy and are never recorded.
     * @param  string|null  $error  The class of the exception reading the step failed with.
     */
    public function __construct(
        public string $step,
        public ?int $pending,
        public ?array $pendingNames,
        public ?int $skipped,
        public ?int $everyRun,
        public ?string $error,
    ) {}
}
