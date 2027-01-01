<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps;

use Carbon\CarbonImmutable;
use Closure;
use Fkrzski\LaravelMcpOps\Console\AboutSection;
use Fkrzski\LaravelMcpOps\Console\InstallCommand;
use Fkrzski\LaravelMcpOps\Contracts\Queues\HorizonHeartbeats;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Recorders\ScheduleRunRecorder;
use Fkrzski\LaravelMcpOps\Recorders\SlowQueryRecorder;
use Fkrzski\LaravelMcpOps\Services\Health\HealthService;
use Fkrzski\LaravelMcpOps\Services\Logs\ExceptionGroupService;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleService;
use Fkrzski\LaravelMcpOps\Support\Health\HealthConfig;
use Fkrzski\LaravelMcpOps\Support\Locations;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\LogSources;
use Fkrzski\LaravelMcpOps\Support\Logs\MessageSummary;
use Fkrzski\LaravelMcpOps\Support\Queries\SlowQueryConfig;
use Fkrzski\LaravelMcpOps\Support\Queues\FailedJobConfig;
use Fkrzski\LaravelMcpOps\Support\Queues\RedisHorizonHeartbeats;
use Fkrzski\LaravelMcpOps\Support\Schedule\ScheduleConfig;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\DeployStep;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\MonitoredQueue;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Laravel\Horizon\Horizon;

final class McpOpsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/mcp-ops.php', 'mcp-ops');

        $this->app->bind(LogSources::class, static fn (Application $app): LogSources => LogSources::fromConfig(self::config($app)->array('mcp-ops.sources')));

        $this->app->bind(LogLimits::class, static function (Application $app): LogLimits {
            $config = self::config($app);

            return new LogLimits(
                defaultEntries: $config->integer('mcp-ops.limits.default_entries'),
                maxEntries: $config->integer('mcp-ops.limits.max_entries'),
                pageCharacters: $config->integer('mcp-ops.limits.page_characters'),
                scanBytes: $config->integer('mcp-ops.limits.scan_bytes'),
                entryCharacters: $config->integer('mcp-ops.limits.entry_characters'),
                lineCharacters: $config->integer('mcp-ops.limits.line_characters'),
                frameCharacters: $config->integer('mcp-ops.limits.frame_characters'),
                // A limit missing from a config published before it existed keeps its default.
                defaultGroups: $config->integer('mcp-ops.limits.default_groups', 10),
                maxGroups: $config->integer('mcp-ops.limits.max_groups', 30),
                defaultJobs: $config->integer('mcp-ops.limits.default_jobs', 10),
                maxJobs: $config->integer('mcp-ops.limits.max_jobs', 50),
                defaultRoutes: $config->integer('mcp-ops.limits.default_routes', 20),
                maxRoutes: $config->integer('mcp-ops.limits.max_routes', 100),
            );
        });

        $this->app->when([ExceptionGroupService::class, MonologRecordService::class, MessageSummary::class, Locations::class, ScheduleRunRecorder::class])
            ->needs('$basePath')
            ->give(static fn (Application $app): string => $app->basePath());

        $this->app->bind(ScheduleConfig::class, static function (Application $app): ScheduleConfig {
            $config = self::config($app);
            $channel = $config->get('mcp-ops.schedule.channel');
            $source = $config->get('mcp-ops.schedule.source');

            // A config published before the schedule tool existed has no source, so the tool stays hidden.
            return new ScheduleConfig(
                record: $config->boolean('mcp-ops.schedule.record', false),
                channel: is_string($channel) && $channel !== '' ? $channel : null,
                source: is_string($source) && $source !== '' ? $source : null,
                toleranceMinutes: $config->integer('mcp-ops.schedule.tolerance_minutes', 5),
            );
        });

        $this->app->when(ScheduleService::class)
            ->needs('$environment')
            ->give(static fn (Application $app): string => $app->environment());

        $this->app->when(ScheduleRunRecorder::class)
            ->needs('$path')
            ->give(static fn (Application $app): string => $app->storagePath('logs/schedule-runs.log'));

        $this->app->bind(HealthConfig::class, static function (Application $app): HealthConfig {
            $config = self::config($app);
            $defaultConnection = $config->string('queue.default');

            // A config published before the health tool existed reads neither a cache store nor a queue.
            /** @var list<string> $cacheStores */
            $cacheStores = $config->array('mcp-ops.health.cache_stores', []);
            /** @var list<string> $queues */
            $queues = $config->array('mcp-ops.health.queues', []);
            $release = $config->get('mcp-ops.health.release');
            $deploySteps = $config->array('mcp-ops.health.deploy_steps', []);

            return new HealthConfig(
                cacheStores: $cacheStores,
                queues: array_map(static fn (string $queue): MonitoredQueue => MonitoredQueue::fromConfig($queue, $defaultConnection), $queues),
                cacheFiles: $config->integer('mcp-ops.health.cache_files', 100_000),
                // env() reads a variable left empty in .env as '', which names no release.
                release: is_string($release) && $release !== '' ? $release : null,
                diskFreePercent: $config->integer('mcp-ops.health.disk_free_percent', 10),
                queueWaitSeconds: $config->integer('mcp-ops.health.queue_wait_seconds', 600),
                // A config published before the deploy steps existed still looks for pending migrations.
                deploySteps: $config->has('mcp-ops.health.deploy_steps')
                    ? array_map(static fn (int|string $name, mixed $step): DeployStep => DeployStep::fromConfig((string) $name, $step), array_keys($deploySteps), $deploySteps)
                    : [DeployStep::migrations($app->databasePath('migrations'))],
            );
        });

        $this->app->when(HealthService::class)
            // The CLI of the tests has OPcache off, so they hand the service a status of their own.
            ->needs(Closure::class)
            ->give(static fn (): Closure => opcache_get_status(...));

        // Taken as the provider registers, which Octane does once per worker, not when a call builds the service.
        $processStartedAt = CarbonImmutable::now();

        $this->app->when(HealthService::class)
            ->needs(CarbonImmutable::class)
            ->give(static fn (): CarbonImmutable => $processStartedAt);

        if (class_exists(Horizon::class)) {
            $this->app->bind(HorizonHeartbeats::class, RedisHorizonHeartbeats::class);
        }

        $this->app->bind(FailedJobConfig::class, static fn (Application $app): FailedJobConfig => FailedJobConfig::fromConfig(self::config($app)->array('queue.failed', [])));

        $this->app->bind(SlowQueryConfig::class, static function (Application $app): SlowQueryConfig {
            $config = self::config($app);
            $channel = $config->get('mcp-ops.slow_queries.channel');
            $source = $config->get('mcp-ops.slow_queries.source');

            return new SlowQueryConfig(
                record: $config->boolean('mcp-ops.slow_queries.record', false),
                thresholdMs: $config->integer('mcp-ops.slow_queries.threshold_ms', 1000),
                channel: is_string($channel) && $channel !== '' ? $channel : null,
                source: is_string($source) && $source !== '' ? $source : null,
            );
        });

        $this->app->when(SlowQueryRecorder::class)
            ->needs('$path')
            ->give(static fn (Application $app): string => $app->storagePath('logs/slow-queries.log'));

        $this->app->bind(LogRedactionService::class, static function (Application $app): LogRedactionService {
            $config = self::config($app);
            $masks = [];

            // A mask missing from a config published before it existed stays on.
            foreach (MaskEnum::cases() as $mask) {
                if ($config->boolean('mcp-ops.masks.'.$mask->value, true)) {
                    $masks[] = $mask;
                }
            }

            /** @var array<string, string> $customMasks */
            $customMasks = $config->array('mcp-ops.custom_masks');

            return new LogRedactionService($masks, $customMasks, self::connectionDrivers($config));
        });
    }

    public function boot(): void
    {
        if ($this->app->make(SlowQueryConfig::class)->record) {
            $this->app->make(SlowQueryRecorder::class)->listen($this->app->make(Dispatcher::class));
        }

        if ($this->app->make(ScheduleConfig::class)->record) {
            $this->app->make(ScheduleRunRecorder::class)->listen($this->app->make(Dispatcher::class));
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/mcp-ops.php' => $this->app->configPath('mcp-ops.php'),
            ], 'mcp-ops-config');

            AboutCommand::add('Mcp Ops', AboutSection::class);

            $this->commands([
                InstallCommand::class,
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function connectionDrivers(ConfigRepository $config): array
    {
        $parser = new ConfigurationUrlParser;
        $drivers = [];

        /** @var array<string, array<string, mixed>|null> $connections */
        $connections = $config->array('database.connections', []);

        foreach ($connections as $name => $connection) {
            if ($connection === null) {
                continue;
            }

            try {
                $connection = $parser->parseConfiguration($connection);
            } catch (InvalidArgumentException) {
                // A malformed URL fails the queries of its connection, but not the tools that read their errors.
            }

            if (is_string($connection['driver'] ?? null)) {
                $drivers[$name] = $connection['driver'];
            }
        }

        return $drivers;
    }

    private static function config(Application $app): ConfigRepository
    {
        return $app->make(ConfigRepository::class);
    }
}
