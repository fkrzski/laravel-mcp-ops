<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Schedule;

use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;

/**
 * The log source named in mcp-ops.schedule.source.
 */
final readonly class ScheduleSource
{
    private const string ERROR = 'mcp-ops.schedule.source must name a source of mcp-ops.sources in the monolog format, which holds the records of the run recorder, or in the console format, which holds the output of schedule:run.';

    public function __construct(
        private LogSources $sources,
        private ScheduleConfig $config,
    ) {}

    /**
     * @return LogSource<LogFormatEnum::Monolog|LogFormatEnum::Console>
     *
     * @throws InvalidLogConfigException
     */
    public function resolve(): LogSource
    {
        try {
            return $this->sources->for(ToolEnum::Schedule)->resolve((string) $this->config->source);
        } catch (InvalidLogConfigException) {
            throw new InvalidLogConfigException(self::ERROR);
        }
    }

    /**
     * Whether it holds the records of the run recorder, rather than the output of schedule:run.
     */
    public function holdsRecords(): bool
    {
        return in_array($this->config->source, $this->sources->for(ToolEnum::Schedule)->namesWithLevels(), true);
    }
}
