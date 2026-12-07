<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;

/**
 * The log sources of mcp-ops.sources in the formats one tool reads, in their configured order.
 *
 * @template-covariant TFormat of LogFormatEnum
 */
final readonly class ToolLogSources
{
    /**
     * @param  list<LogSource<TFormat>>  $sources
     */
    public function __construct(
        private ToolEnum $tool,
        private array $sources,
    ) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn (LogSource $source): string => $source->name, $this->sources);
    }

    /**
     * @return list<string>
     */
    public function namesWithLevels(): array
    {
        $names = [];

        foreach ($this->sources as $source) {
            if ($source->format->hasLevels()) {
                $names[] = $source->name;
            }
        }

        return $names;
    }

    /**
     * The first one, which the tool reads while the agent names none.
     *
     * @return LogSource<TFormat>
     *
     * @throws InvalidLogConfigException
     */
    public function default(): LogSource
    {
        return $this->sources[0] ?? throw new InvalidLogConfigException("mcp-ops.sources holds no source in the {$this->formats()} format, which {$this->tool->value} reads.");
    }

    /**
     * @return LogSource<TFormat>
     *
     * @throws InvalidLogConfigException
     */
    public function resolve(string $name): LogSource
    {
        foreach ($this->sources as $source) {
            if ($source->name === $name) {
                return $source;
            }
        }

        throw new InvalidLogConfigException("mcp-ops.sources holds no {$name} source in the {$this->formats()} format, which {$this->tool->value} reads.");
    }

    private function formats(): string
    {
        return implode(' or ', array_column($this->tool->formats(), 'value'));
    }
}
