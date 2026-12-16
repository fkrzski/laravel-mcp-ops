<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;

/**
 * The log sources of mcp-ops.sources, in their configured order.
 */
final readonly class LogSources
{
    /**
     * @param  non-empty-list<LogSource>  $sources
     */
    public function __construct(private array $sources) {}

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws InvalidLogConfigException
     */
    public static function fromConfig(array $config): self
    {
        $sources = [];

        foreach ($config as $name => $source) {
            if (! is_array($source)) {
                throw new InvalidLogConfigException("mcp-ops.sources.{$name} must be an array with a format and a path.");
            }

            $sources[] = LogSource::fromConfig((string) $name, $source);
        }

        if ($sources === []) {
            throw new InvalidLogConfigException('mcp-ops.sources needs at least one log source.');
        }

        return new self($sources);
    }

    /**
     * @return list<LogSource>
     */
    public function all(): array
    {
        return $this->sources;
    }

    /**
     * The sources in the formats the tool reads.
     *
     * @return ($tool is ToolEnum::LogEntries ? ToolLogSources<LogFormatEnum::Monolog|LogFormatEnum::Console> : ($tool is ToolEnum::Exceptions ? ToolLogSources<LogFormatEnum::Monolog> : ($tool is ToolEnum::Requests ? ToolLogSources<LogFormatEnum::Caddy|LogFormatEnum::Combined> : ($tool is ToolEnum::Schedule ? ToolLogSources<LogFormatEnum::Console> : ToolLogSources<never>))))
     */
    public function for(ToolEnum $tool): ToolLogSources
    {
        $sources = [];

        foreach ($this->sources as $source) {
            if ($source->isInFormat(...$tool->formats())) {
                $sources[] = $source;
            }
        }

        // @phpstan-ignore return.type (the types above repeat ToolEnum::formats(), which PHPStan cannot follow into the filter)
        return new ToolLogSources($tool, $sources);
    }
}
