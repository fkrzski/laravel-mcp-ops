<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Console;

use Closure;
use Fkrzski\LaravelMcpOps\Enums\ToolEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Support\Health\HealthConfig;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Queries\SlowQueryConfig;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\Support\ToolAccess;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\DeployStep;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * @internal
 */
final readonly class AboutSection
{
    public function __construct(
        private ConfigRepository $config,
        private LogSources $sources,
        private LogRedactionService $logRedactionService,
        private ToolAccess $toolAccess,
        private ScheduleConfig $scheduleConfig,
        private HealthConfig $healthConfig,
        private SlowQueryConfig $slowQueryConfig,
    ) {}

    /**
     * @return array<string, Closure(): string>
     */
    public function __invoke(): array
    {
        return [
            'Tools' => $this->tools(...),
            'Ability' => $this->ability(...),
            'Log sources' => $this->logSources(...),
            'Schedule source' => $this->scheduleSource(...),
            'Schedule runs' => $this->scheduleRuns(...),
            'Deploy steps' => $this->deploySteps(...),
            'Masks' => $this->masks(...),
            'Slow queries' => $this->slowQueries(...),
        ];
    }

    private function tools(): string
    {
        return implode(', ', array_map(
            fn (ToolEnum $tool): string => $this->toolAccess->isSwitchedOn($tool) ? $tool->value : $tool->value.' (off)',
            ToolEnum::cases(),
        ));
    }

    private function ability(): string
    {
        $ability = $this->config->get('mcp-ops.ability');

        return is_string($ability) ? $ability : 'none';
    }

    private function logSources(): string
    {
        return implode(', ', array_map(
            static fn (LogSource $source): string => sprintf('%s (%s, %s)', $source->name, $source->format->value, $source->rotation->value ?? $source->backups.' backups'),
            $this->sources->all(),
        ));
    }

    private function scheduleSource(): string
    {
        return $this->scheduleConfig->source ?? 'none';
    }

    private function scheduleRuns(): string
    {
        return $this->scheduleConfig->record ? 'to '.$this->recordsTo($this->scheduleConfig->channel, 'schedule-runs.log') : 'off';
    }

    private function deploySteps(): string
    {
        $names = array_map(static fn (DeployStep $step): string => $step->name, $this->healthConfig->deploySteps);

        return $names === [] ? 'none' : implode(', ', $names);
    }

    private function slowQueries(): string
    {
        if (! $this->slowQueryConfig->record) {
            return 'off';
        }

        return sprintf('over %d ms, to %s', $this->slowQueryConfig->thresholdMs, $this->recordsTo($this->slowQueryConfig->channel, 'slow-queries.log'));
    }

    private function recordsTo(?string $channel, string $file): string
    {
        return $channel === null ? $file : 'the '.$channel.' channel';
    }

    private function masks(): string
    {
        ['masks' => $masks, 'customMasks' => $customMasks] = $this->logRedactionService->maskMeta();

        if ($customMasks > 0) {
            $masks[] = $customMasks.' custom';
        }

        return $masks === [] ? 'none' : implode(', ', $masks);
    }
}
