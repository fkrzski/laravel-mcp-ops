<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
use Fkrzski\LaravelMcpOps\Contracts\Queues\HorizonHeartbeats;
use Fkrzski\LaravelMcpOps\Dto\Logs\ConsoleLineDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledEventDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Mcp\Prompts\AfterDeployPrompt;
use Fkrzski\LaravelMcpOps\Mcp\Prompts\TriagePrompt;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Fkrzski\LaravelMcpOps\Services\Queues\QueueService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Mcp\Request;
use Mockery\MockInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\Fixtures\ArrayHorizonHeartbeats;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Feature');

// Arch tests run no package code, so the mutation run leaves them out: they kill no mutant and can outlast its time limit.
pest()->group('arch')->in('Arch');

pest()->tia()
    ->locally()
    ->defaultBranch('master');

function showEveryTool(): void
{
    config([
        'mcp-ops.sources.server' => ['format' => 'caddy', 'path' => storage_path('logs/server.log')],
        'mcp-ops.schedule.source' => 'laravel',
        'mcp-ops.slow_queries.source' => 'laravel',
    ]);
    fakeHorizon();
}

/**
 * The text a prompt hands the agent for these arguments.
 *
 * @param  array<string, string>  $arguments
 */
function promptText(TriagePrompt|AfterDeployPrompt $prompt, array $arguments = []): string
{
    return (string) $prompt->handle(new Request($arguments))->content();
}

/**
 * A throwaway directory for log files: parallel test processes each get their own.
 */
function logDirectory(): string
{
    $directory = sys_get_temp_dir().'/laravel-mcp-ops-logs-'.getmypid().'-'.Str::random(8);
    File::ensureDirectoryExists($directory);

    return $directory;
}

/**
 * An empty database in memory as the default connection, for the tables of the deploy steps.
 */
function useDeployDatabase(): void
{
    config(['database.default' => 'deploy', 'database.connections.deploy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
}

/**
 * The table of a deploy step once these files ran.
 *
 * @param  list<string>  $names
 */
function recordDeployFiles(string $table, string $column, array $names, ?string $connection = null): void
{
    Schema::connection($connection)->create($table, static function (Blueprint $blueprint) use ($column): void {
        $blueprint->id();
        $blueprint->string($column);
        $blueprint->integer('batch');
    });

    DB::connection($connection)->table($table)->insert(array_map(static fn (string $name): array => [$column => $name, 'batch' => 1], $names));
}

/**
 * An empty table for the failed jobs in a database in memory, as Laravel's migration makes it, and queue.failed pointing at it.
 */
function useFailedJobsTable(string $driver = 'database-uuids'): void
{
    config([
        'database.connections.failed' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'queue.failed' => ['driver' => $driver, 'database' => 'failed', 'table' => 'failed_jobs'],
    ]);

    Schema::connection('failed')->create('failed_jobs', static function (Blueprint $blueprint): void {
        $blueprint->id();
        $blueprint->string('uuid')->nullable()->unique();
        $blueprint->text('connection');
        $blueprint->text('queue');
        $blueprint->longText('payload');
        $blueprint->longText('exception');
        $blueprint->timestamp('failed_at')->useCurrent();
    });
}

/**
 * A job that failed at this time, written to the store of queue.failed as the queue workers of Laravel write it.
 *
 * @param  string|null  $payload  In place of the one Laravel makes for the job.
 */
function storeFailedJob(string $failedAt, string $job = 'App\\Jobs\\SyncOrders', ?string $exception = null, string $queue = 'default', ?string $payload = null, ?string $uuid = null): void
{
    $uuid ??= (string) Str::uuid();
    $payload ??= json_encode([
        'uuid' => $uuid,
        'displayName' => $job,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'maxTries' => 3,
        'failOnTimeout' => false,
        'backoff' => null,
        'data' => ['commandName' => $job, 'command' => 'O:19:"App\\Jobs\\SyncOrders":1:{s:5:"email";s:16:"jane@example.com";}'],
    ], JSON_THROW_ON_ERROR);

    $record = ['connection' => 'redis', 'queue' => $queue, 'payload' => $payload, 'exception' => $exception ?? printedException(), 'failed_at' => $failedAt];

    if (config('queue.failed.driver') === 'file') {
        $path = config()->string('queue.failed.path');
        /** @var list<array<string, mixed>> $jobs */
        $jobs = File::exists($path) ? File::json($path) : [];
        File::put($path, json_encode([['id' => $uuid, ...$record, 'failed_at_timestamp' => CarbonImmutable::parse($failedAt)->getTimestamp()], ...$jobs], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return;
    }

    DB::connection('failed')->table('failed_jobs')->insert(['uuid' => $uuid, ...$record]);
}

/**
 * An exception as PHP prints it into the store of failed jobs.
 *
 * @param  string  $thrownAt  file:line
 * @param  list<string>  $frames
 * @param  string|null  $cause  Of printedException(), which PHP prints first.
 */
function printedException(string $class = 'RuntimeException', string $message = 'Orders timed out', string $thrownAt = '/app/app/Services/OrderClient.php:41', array $frames = [], ?string $cause = null): string
{
    $trace = array_map(static fn (int $index, string $frame): string => "#{$index} {$frame}\n", array_keys($frames), $frames);

    return ($cause === null ? '' : $cause."\n\nNext ").$class.($message === '' ? '' : ': '.$message)." in {$thrownAt}\nStack trace:\n".implode('', $trace).'#'.count($frames).' {main}';
}

function logLimits(?int $pageCharacters = null, ?int $scanBytes = null, ?int $entryCharacters = null, ?int $lineCharacters = null, ?int $frameCharacters = null): LogLimits
{
    $limits = app(LogLimits::class);

    return new LogLimits(
        $limits->defaultEntries,
        $limits->maxEntries,
        $pageCharacters ?? $limits->pageCharacters,
        $scanBytes ?? $limits->scanBytes,
        $entryCharacters ?? $limits->entryCharacters,
        $lineCharacters ?? $limits->lineCharacters,
        $frameCharacters ?? $limits->frameCharacters,
        $limits->defaultGroups,
        $limits->maxGroups,
        $limits->defaultJobs,
        $limits->maxJobs,
        $limits->defaultRoutes,
        $limits->maxRoutes,
    );
}

function monologRecordService(?LogLimits $limits = null, ?LogRedactionService $redaction = null, string $basePath = '/app'): MonologRecordService
{
    return new MonologRecordService($redaction ?? new LogRedactionService(MaskEnum::cases(), []), $limits ?? logLimits(), $basePath);
}

/**
 * A record as Laravel's monolog channels write it; frames turn it into a reported exception, previous frames chain a cause to it.
 *
 * @param  list<string>  $frames
 * @param  list<string>  $previous
 */
function monologLogRecord(string $time, string $level, string $message, array $frames = [], array $previous = []): string
{
    if ($frames === []) {
        return "[{$time}] production.{$level}: {$message} \n";
    }

    $record = "[{$time}] production.{$level}: {$message} {\"userId\":42,\"exception\":\"[object] (RuntimeException(code: 0): {$message} at /app/app/Services/FooService.php:12)\n".monologLogTrace($frames);

    if ($previous !== []) {
        $record .= "\n[previous exception] [object] (PDOException(code: 42S22): Column not found at /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:406)\n".monologLogTrace($previous);
    }

    return $record."\"} \n";
}

/**
 * @param  list<string>  $frames
 */
function monologLogTrace(array $frames): string
{
    $trace = array_map(static fn (int $index, string $frame): string => "#{$index} {$frame}", array_keys($frames), $frames);

    return "[stacktrace]\n".implode("\n", $trace)."\n#".count($frames)." {main}\n";
}

/**
 * A reported exception as Laravel logs it: the exception sits in the JSON context, so its backslashes and quotes come escaped.
 *
 * @param  string  $thrownAt  file:line
 * @param  list<string>  $frames
 * @param  string  $causes  Of exceptionLogCause(), the nearest one first.
 */
function exceptionLogRecord(string $time, string $class, string $message, string $thrownAt, array $frames = [], string $level = 'ERROR', string $causes = ''): string
{
    $exception = "[object] ({$class}(code: 0): {$message} at {$thrownAt})\n".monologLogTrace($frames).$causes;

    return "[{$time}] production.{$level}: {$message} {\"userId\":42,\"exception\":\"".strtr($exception, ['\\' => '\\\\', '"' => '\\"'])."\"} \n";
}

/**
 * A previous exception of exceptionLogRecord().
 *
 * @param  list<string>  $frames
 */
function exceptionLogCause(string $class, string $message, string $thrownAt, array $frames = []): string
{
    return "\n[previous exception] [object] ({$class}(code: 0): {$message} at {$thrownAt})\n".monologLogTrace($frames);
}

/**
 * A record of the slow query recorder as Laravel's formatter writes it, which turns the escaped line breaks of the context back into line breaks.
 *
 * @param  array<string, mixed>  $context  Keys set over the defaults.
 * @param  list<string>  $without  Keys of the context to leave out.
 * @param  array<string, mixed>  $extra  What a processor adds, such as the Context of Laravel.
 */
function slowQueryLogRecord(string $time, array $context = [], array $without = [], array $extra = [], string $message = 'Slow query'): string
{
    $context = Arr::except([
        'ms' => 1_500.0,
        'connection' => 'mysql',
        'sql' => 'select * from `orders` where `id` = ?',
        'location' => 'app/Services/OrderService.php:88',
        'origin' => 'GET orders/{order}',
        ...$context,
    ], $without);

    return new LineFormatter(null, 'Y-m-d H:i:s', true, true, true)->format(new LogRecord(CarbonImmutable::parse($time), 'production', Level::Warning, $message, $context, $extra));
}

/**
 * A record of the run recorder as Laravel's formatter writes it.
 *
 * @param  array<string, mixed>  $context  Next to the task and the state.
 */
function scheduleRunRecord(string $time, string $task, string $state, array $context = [], string $message = 'Scheduled task'): string
{
    return new LineFormatter(null, 'Y-m-d H:i:s', true, true, true)->format(new LogRecord(CarbonImmutable::parse($time), 'production', Level::Info, $message, ['task' => $task, 'state' => $state, ...$context]));
}

/**
 * Both records of a run, its end written once these milliseconds passed.
 */
function recordedRun(string $startedAt, string $task, int $ms = 1_000, string $state = 'done'): string
{
    return scheduleRunRecord($startedAt, $task, 'started').scheduleRunRecord(CarbonImmutable::parse($startedAt)->addMilliseconds($ms)->format('Y-m-d H:i:s'), $task, $state, ['startedAt' => $startedAt, 'ms' => $ms]);
}

/**
 * A handled request as Caddy's access logger writes it through FrankenPHP, with the address, the headers and the query string none of the tools may return.
 *
 * @param  array<string, mixed>  $changes  Fields to set by their dot path, or to leave out with null.
 */
function caddyLogLine(string $time, string $method = 'GET', string $uri = '/', int $status = 200, float $duration = 0.012_34, array $changes = []): string
{
    $entry = [
        'level' => 'info',
        'ts' => CarbonImmutable::parse($time)->getTimestamp() + 0.123_456,
        'logger' => 'http.log.access.log0',
        'msg' => 'handled request',
        'request' => [
            'remote_ip' => '203.0.113.7',
            'remote_port' => '51234',
            'client_ip' => '203.0.113.7',
            'proto' => 'HTTP/2.0',
            'method' => $method,
            'host' => 'example.com',
            'uri' => $uri,
            'headers' => ['User-Agent' => ['Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/145.0'], 'Referer' => ['https://jane.example.org/profile']],
        ],
        'bytes_read' => 0,
        'user_id' => '',
        'duration' => $duration,
        'size' => 5_120,
        'status' => $status,
        'resp_headers' => ['Content-Type' => ['text/html; charset=utf-8']],
    ];

    foreach ($changes as $path => $value) {
        $value === null ? Arr::forget($entry, $path) : Arr::set($entry, $path, $value);
    }

    return json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
}

/**
 * A request as nginx writes it in the combined format, with the address, the user, the referer and the user agent none of the tools may return.
 *
 * @param  string  $after  Fields the server writes after the user agent, such as the time it took.
 */
function combinedLogLine(string $time, string $method = 'GET', string $uri = '/', int $status = 200, string $size = '5120', string $after = ''): string
{
    return '203.0.113.7 - jane ['.CarbonImmutable::parse($time)->format('d/M/Y:H:i:s O')."] \"{$method} {$uri} HTTP/2.0\" {$status} {$size} \"https://jane.example.org/profile\" \"Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/145.0\"{$after}\n";
}

/**
 * The records a format makes of lines as a file holds them, each ended by a newline: newest first, each with the byte offsets it starts and ends at.
 *
 * @template TRecord of MonologRecordDto|ConsoleLineDto|HandledRequestDto
 *
 * @param  LogFormat<TRecord>  $format
 * @param  list<string>  $lines  Oldest first, as they are appended.
 * @return list<array{array{int, int}, TRecord}>
 */
function logFormatRecords(LogFormat $format, array $lines): array
{
    $readBack = [];
    $start = 0;

    foreach ($lines as $line) {
        array_unshift($readBack, [$start, $start + strlen($line) + 1, $line]);
        $start += strlen($line) + 1;
    }

    $records = [];

    foreach ($format->records($readBack) as $offsets => $record) {
        $records[] = [$offsets, $record];
    }

    return $records;
}

/**
 * @param  list<string>  $records  Oldest first, as they are appended.
 */
function writeLogFile(string $directory, string $file, array $records): void
{
    File::put($directory.'/'.$file, implode('', $records));
}

/**
 * @param  list<string>  $records
 */
function writeGzippedLogFile(string $directory, string $file, array $records): void
{
    File::put($directory.'/'.$file, (string) gzencode(implode('', $records)));
}

/**
 * A command route file of the console kernel, like routes/console.php: only the console kernel loads it, so the Schedule stays empty until a tool loads it.
 *
 * @param  string  $definitions  PHP code that may use the Artisan and Schedule facades.
 */
function scheduleRoutes(string $directory, string $definitions): string
{
    $path = $directory.'/console.php';
    File::put($path, "<?php\n\nuse Illuminate\\Support\\Facades\\Artisan;\nuse Illuminate\\Support\\Facades\\Schedule;\n\n{$definitions}\n");

    /** @var Kernel $kernel */
    $kernel = app(ConsoleKernel::class);
    $kernel->addCommandRoutePaths([$path]);

    return $path;
}

/**
 * A task as the schedule loader keeps it, with the defaults of a command run every minute.
 *
 * @param  list<string>  $environments
 */
function scheduledEvent(
    string $logKey,
    ?string $description = null,
    ?string $command = null,
    string $expression = '* * * * *',
    string $timezone = 'UTC',
    bool $withoutOverlapping = false,
    bool $onOneServer = false,
    bool $inBackground = false,
    array $environments = [],
    bool $filtered = false,
): ScheduledEventDto {
    return new ScheduledEventDto($description, $command, $logKey, $expression, $timezone, $withoutOverlapping, $onOneServer, $inBackground, $environments, $filtered);
}

function scheduleRunLine(string $time, string $logKey, ?string $result = 'DONE', string $duration = '638.44ms', bool $inBackground = false): string
{
    $line = "  {$time} Running [{$logKey}]".($inBackground ? ' in background' : '').' ';

    return $result === null ? $line : $line.str_repeat('.', 12)." {$duration} {$result}\n";
}

/**
 * What schedule:run writes for an artisan command, which the console quotes in double quotes on Windows.
 */
function artisanLogKey(string $command): string
{
    return ConsoleApplication::artisanBinary().' '.$command;
}

/**
 * Horizon as its repositories and its heartbeats hand it over, bound in place of its own; a repository left out holds nothing.
 *
 * @param  array<array-key, object>  $masters  As MasterSupervisorRepository::all() returns them, keyed as the records they were filtered from.
 * @param  array<array-key, object>  $supervisors  As SupervisorRepository::all() returns them.
 * @param  array<int, array<string, mixed>>  $workload  As WorkloadRepository::get() returns it.
 * @param  array<array-key, int>  $heartbeats  The Unix time of the last heartbeat of each master supervisor, by its name.
 */
function fakeHorizon(array $masters = [], array $supervisors = [], array $workload = [], array $heartbeats = [], ?JobRepository $jobs = null, ?MetricsRepository $metrics = null, ?LogLimits $limits = null): QueueService
{
    /** @var MasterSupervisorRepository&MockInterface $masterRepository */
    $masterRepository = Mockery::mock(MasterSupervisorRepository::class);
    $masterRepository->shouldReceive('all')->andReturn($masters);

    /** @var SupervisorRepository&MockInterface $supervisorRepository */
    $supervisorRepository = Mockery::mock(SupervisorRepository::class);
    $supervisorRepository->shouldReceive('all')->andReturn($supervisors);

    /** @var WorkloadRepository&MockInterface $workloadRepository */
    $workloadRepository = Mockery::mock(WorkloadRepository::class);
    $workloadRepository->shouldReceive('get')->andReturn($workload);

    app()->instance(MasterSupervisorRepository::class, $masterRepository);
    app()->instance(SupervisorRepository::class, $supervisorRepository);
    app()->instance(WorkloadRepository::class, $workloadRepository);
    app()->instance(JobRepository::class, $jobs ?? failedJobs([]));
    app()->instance(MetricsRepository::class, $metrics ?? Mockery::mock(MetricsRepository::class));
    app()->instance(HorizonHeartbeats::class, new ArrayHorizonHeartbeats($heartbeats));
    app()->instance(LogLimits::class, $limits ?? logLimits());

    return app(QueueService::class);
}

function masterRecord(string $name, string $status = 'running', ?string $environment = 'production'): object
{
    return (object) ['name' => $name, 'environment' => $environment, 'pid' => '4021', 'status' => $status, 'supervisors' => [$name.':tracking']];
}

/**
 * @param  mixed  $processes  The worker processes of each connection:queue, as Horizon decodes them.
 */
function supervisorRecord(string $master, string $name, mixed $processes, string $status = 'running'): object
{
    return (object) ['name' => $master.':'.$name, 'master' => $master, 'pid' => '4022', 'status' => $status, 'processes' => $processes, 'options' => ['queue' => $name, 'balance' => 'auto']];
}

/**
 * A job Horizon keeps as failed, as JobRepository::getFailed() hands it over.
 *
 * @param  array<string, mixed>  $fields
 */
function failedJobRecord(int $index, array $fields = []): object
{
    return (object) [
        'id' => 'job-'.$index,
        'connection' => 'redis',
        'queue' => 'mails',
        'name' => 'App\\Jobs\\SendReportJob',
        'status' => 'failed',
        'payload' => json_encode(['uuid' => 'job-'.$index, 'displayName' => 'App\\Jobs\\SendReportJob', 'data' => ['command' => 'O:22:"App\\Jobs\\SendReportJob":1:{s:5:"email";s:16:"jane@example.com";}'], 'tags' => ['App\\Models\\User:42', 'steam:76561198000000001'], 'attempts' => 3]),
        'exception' => "RuntimeException: Report failed in /app/app/Jobs/SendReportJob.php:31\nStack trace:\n#0 /app/vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php(36): App\\Jobs\\SendReportJob->handle()\n#1 {main}",
        'context' => '{"email":"jane@example.com"}',
        'failed_at' => '1793880000.4815',
        'completed_at' => null,
        'retried_by' => null,
        'reserved_at' => '1793879990.1',
        'delay' => null,
        'index' => $index,
        ...$fields,
    ];
}

/**
 * A job repository holding these failed jobs, newest first, which getFailed() hands over a batch at a time after the index of the job before them.
 *
 * @param  list<object>  $records  Of failedJobRecord(), each with its own position as index.
 */
function failedJobs(array $records, int $batchSize = 50, int $failed = 0, int $recentlyFailed = 0): JobRepository
{
    /** @var JobRepository&MockInterface $jobs */
    $jobs = Mockery::mock(JobRepository::class);
    $jobs->shouldReceive('getFailed')
        ->with(Mockery::on(static fn (mixed $afterIndex): bool => $afterIndex === null || is_string($afterIndex)))
        ->andReturnUsing(static fn (?string $afterIndex): Collection => collect(array_slice($records, (int) ($afterIndex ?? -1) + 1, $batchSize)));
    $jobs->shouldReceive('countFailed')->andReturn($failed);
    $jobs->shouldReceive('countRecentlyFailed')->andReturn($recentlyFailed);

    return $jobs;
}

/**
 * A metrics repository measuring these queues and jobs.
 *
 * @param  array<string, array{int, float, array<array-key, object>}>  $queues  The throughput, runtime and snapshots of each queue.
 * @param  array<string, array{int, float, array<array-key, object>}>  $jobs  The same of each job.
 * @param  mixed  $measuredQueues  What measuredQueues() answers, the names of $queues by default.
 * @param  mixed  $measuredJobs  What measuredJobs() answers, the names of $jobs by default.
 */
function horizonMetrics(array $queues = [], array $jobs = [], mixed $measuredQueues = null, mixed $measuredJobs = null): MetricsRepository
{
    /** @var MetricsRepository&MockInterface $metrics */
    $metrics = Mockery::mock(MetricsRepository::class);
    $metrics->shouldReceive('measuredQueues')->andReturn($measuredQueues ?? array_keys($queues));
    $metrics->shouldReceive('measuredJobs')->andReturn($measuredJobs ?? array_keys($jobs));

    foreach ($queues as $queue => [$throughput, $runtime, $snapshots]) {
        $metrics->shouldReceive('throughputForQueue')->with($queue)->andReturn($throughput);
        $metrics->shouldReceive('runtimeForQueue')->with($queue)->andReturn($runtime);
        $metrics->shouldReceive('snapshotsForQueue')->with($queue)->andReturn($snapshots);
    }

    foreach ($jobs as $job => [$throughput, $runtime, $snapshots]) {
        $metrics->shouldReceive('throughputForJob')->with($job)->andReturn($throughput);
        $metrics->shouldReceive('runtimeForJob')->with($job)->andReturn($runtime);
        $metrics->shouldReceive('snapshotsForJob')->with($job)->andReturn($snapshots);
    }

    return $metrics;
}

function metricsSnapshot(string $time, mixed $throughput, mixed $runtime, mixed $wait = null): object
{
    $snapshot = ['throughput' => $throughput, 'runtime' => $runtime, 'time' => CarbonImmutable::parse($time)->getTimestamp()];

    return (object) ($wait === null ? $snapshot : [...$snapshot, 'wait' => $wait]);
}
