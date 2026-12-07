<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support;

use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Container\Container;
use Laravel\Mcp\Server\Tool;

/**
 * Decides who sees and calls a tool: every tool asks it from its shouldRegister().
 */
final readonly class ToolAccess
{
    public function __construct(
        private ConfigRepository $config,
        private Gate $gate,
        private Container $container,
    ) {}

    /**
     * The tool is switched on in mcp-ops.tools, the user has the ability set in mcp-ops.ability, and the source the tool reads is there.
     *
     * @param  bool  $sourceAvailable  Whether what the tool reads exists in this application, as the tool alone can tell.
     */
    public function allows(ToolEnum $tool, bool $sourceAvailable = true): bool
    {
        return $sourceAvailable && $this->isSwitchedOn($tool) && $this->hasAbility();
    }

    /**
     * Whether the user sees the tool, its source included, as its own shouldRegister() decides: a prompt names no other tool.
     */
    public function sees(ToolEnum $tool): bool
    {
        /** @var Tool $instance */
        $instance = $this->container->make($tool->tool());

        return $instance->eligibleForRegistration();
    }

    /**
     * A tool missing from mcp-ops.tools, as in a config published before the tool existed, is on.
     */
    public function isSwitchedOn(ToolEnum $tool): bool
    {
        return $this->config->boolean('mcp-ops.tools.'.$tool->value, true);
    }

    private function hasAbility(): bool
    {
        $ability = $this->config->get('mcp-ops.ability');

        return ! is_string($ability) || $this->gate->allows($ability);
    }
}
