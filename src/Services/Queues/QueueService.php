<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Queues;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Contracts\Queues\HorizonHeartbeats;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobsDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\HorizonRetentionDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\MasterSupervisorDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\MeasuredMetricsDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\MetricsSnapshotDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\QueueMetricsDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\QueuesMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\QueueStatusDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\QueueWorkloadDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\SplitQueueDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\SupervisorDto;
use Fkrzski\LaravelMcpOps\Enums\Queues\HorizonStatusEnum;
use Fkrzski\LaravelMcpOps\Enums\Queues\QueuesViewEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;

/**
 * Reads the state of Horizon from its Redis for the queues MCP tool, through the repositories of Horizon and its heartbeats, without changing any of it.
 */
final readonly class QueueService
{
    private const string STATUS_NOTE = 'The state of Horizon, read from its Redis. status is inactive when no master supervisor sent a heartbeat in the last 14 seconds, so no job runs; lastHeartbeatAt then tells when the last one stopped. masters lists the running ones with their supervisors and the worker processes of each connection:queue they work. workload tells for each queue the jobs ready to run now, how many seconds Horizon expects its processes to need to clear it, and how many processes work it. failedJobs counts the jobs that failed within meta.retention.recentFailedMinutes: read them with view failed, and what the workers wrote with log-entries.';

    /** Filled with the limits an exception is cut at, then the jobs and the characters of a page; one literal, so no sentence of it can go missing. */
    private const string FAILED_NOTE = 'The failed jobs Horizon keeps, newest first, for meta.retention.failedMinutes. A job comes without its arguments, which carry the data of the people it ran for. Its name, tags and exception are masked, and a model tag, the class of a model and its key, keeps the class while the key becomes [key] under the user_ids mask. The exception is cut short as an entry of log-entries: it keeps frame #0 and the frames outside vendor/. %s A page holds at most %d jobs and about %s characters of exceptions: pass nextCursor back as cursor for older ones; it is null once none is left. A job that fails meanwhile shifts the pages, so a job can show up twice.';

    /** Filled with the jobs listed at most. */
    private const string METRICS_NOTE = 'Throughput and average runtime in ms of each queue and job, as Horizon measures them. throughput and runtimeMs count the jobs since the last snapshot (lastSnapshotAt), or since the metrics started without one. snapshots, oldest first, are what each run of horizon:snapshot stored for the jobs since the run before it, with how many seconds a job pushed to a queue would then have waited; a throughput of null means nothing ran. Horizon keeps meta.retention.jobSnapshots and queueSnapshots of them, so they reach back as many runs of horizon:snapshot, and they stay empty while the application never runs it. jobs lists the %d busiest of totalJobs, by the jobs that ran over the snapshots and since the last one.';

    public function __construct(
        private MasterSupervisorRepository $masters,
        private SupervisorRepository $supervisors,
        private WorkloadRepository $workload,
        private JobRepository $jobs,
        private MetricsRepository $metrics,
        private HorizonHeartbeats $heartbeats,
        private ConfigRepository $config,
        private LogRedactionService $logRedactionService,
        private MonologRecordService $monologRecordService,
        private LogLimits $limits,
    ) {}

    public function status(): QueueStatusDto
    {
        $heartbeats = $this->heartbeats->all();
        $masters = $this->masterSupervisors($heartbeats);

        return new QueueStatusDto(
            meta: $this->meta(QueuesViewEnum::Status),
            status: $this->horizonStatus($masters),
            lastHeartbeatAt: $heartbeats === [] ? null : $this->time(max($heartbeats)),
            failedJobs: self::integer($this->jobs->countRecentlyFailed()),
            masters: $masters,
            workload: array_map($this->queueWorkload(...), array_values($this->workload->get())),
            note: self::STATUS_NOTE,
        );
    }

    /**
     * A page of the failed jobs, newest first.
     *
     * @param  int|null  $cursor  The index of the last job of the page before, as nextCursor tells it.
     */
    public function failed(int $limit, ?int $cursor): FailedJobsDto
    {
        $jobs = [];
        $characters = 0;
        $after = $cursor;

        // Horizon hands the jobs over a few dozen at a time, after the index it takes as a string.
        do {
            $batch = $this->jobs->getFailed($after === null ? null : (string) $after);

            foreach ($batch as $record) {
                // Another job is left after a full page.
                if (count($jobs) === $limit) {
                    return $this->failedPage($limit, $jobs, $after);
                }

                $fields = $this->fields($record);
                $job = $this->failedJob($fields);
                $length = strlen($job->exception ?? '');

                if ($jobs !== [] && $characters + $length > $this->limits->pageCharacters) {
                    return $this->failedPage($limit, $jobs, $after);
                }

                $jobs[] = $job;
                $characters += $length;
                $after = self::integer($fields['index'] ?? null);
            }
        } while ($batch->isNotEmpty());

        return $this->failedPage($limit, $jobs, next: null);
    }

    /**
     * The metrics of every queue and of the busiest jobs.
     */
    public function metrics(int $limit): QueueMetricsDto
    {
        $queues = array_map(fn (string $queue): MeasuredMetricsDto => new MeasuredMetricsDto(
            name: $queue,
            throughput: self::integer($this->metrics->throughputForQueue($queue)),
            runtimeMs: round($this->metrics->runtimeForQueue($queue), 2),
            snapshots: $this->snapshots($this->metrics->snapshotsForQueue($queue)),
        ), $this->names($this->metrics->measuredQueues()));

        $jobs = array_map(fn (string $job): MeasuredMetricsDto => new MeasuredMetricsDto(
            name: $this->logRedactionService->redact($job),
            throughput: self::integer($this->metrics->throughputForJob($job)),
            runtimeMs: round($this->metrics->runtimeForJob($job), 2),
            snapshots: $this->snapshots($this->metrics->snapshotsForJob($job)),
        ), $this->names($this->metrics->measuredJobs()));

        // usort() is stable, so jobs that ran as often keep the order of their names.
        usort($jobs, static fn (MeasuredMetricsDto $first, MeasuredMetricsDto $second): int => self::ran($second) <=> self::ran($first));

        $snapshotTimes = array_merge(...array_map(
            static fn (MeasuredMetricsDto $measured): array => array_map(static fn (MetricsSnapshotDto $snapshot): string => $snapshot->time, $measured->snapshots),
            [...$queues, ...$jobs],
        ));

        return new QueueMetricsDto(
            meta: $this->meta(QueuesViewEnum::Metrics),
            lastSnapshotAt: $snapshotTimes === [] ? null : max($snapshotTimes),
            queues: $queues,
            jobs: array_slice($jobs, 0, $limit),
            totalJobs: count($jobs),
            note: sprintf(self::METRICS_NOTE, $limit),
        );
    }

    private function meta(QueuesViewEnum $view): QueuesMetaDto
    {
        $failedMinutes = $this->configured('horizon.trim.failed', 10080);

        return new QueuesMetaDto(
            ...$this->logRedactionService->maskMeta(),
            view: $view,
            checkedAt: CarbonImmutable::now()->format('Y-m-d H:i:s'),
            timezone: date_default_timezone_get(),
            // The defaults of Horizon, for a config that leaves them out.
            retention: new HorizonRetentionDto(
                failedMinutes: $failedMinutes,
                recentFailedMinutes: $this->configured('horizon.trim.recent_failed', $failedMinutes),
                jobSnapshots: $this->configured('horizon.metrics.trim_snapshots.job', 24),
                queueSnapshots: $this->configured('horizon.metrics.trim_snapshots.queue', 24),
            ),
        );
    }

    /**
     * The running master supervisors by name, each with its supervisors.
     *
     * @param  array<array-key, int>  $heartbeats
     * @return list<MasterSupervisorDto>
     */
    private function masterSupervisors(array $heartbeats): array
    {
        /** @var array<string, list<SupervisorDto>> $supervisors */
        $supervisors = [];

        foreach ($this->supervisors->all() as $record) {
            $fields = $this->fields($record);
            $supervisors[self::string($fields, 'master')][] = new SupervisorDto(
                name: self::string($fields, 'name'),
                status: self::string($fields, 'status'),
                processes: $this->processes($fields['processes'] ?? null),
            );
        }

        $masters = [];

        foreach ($this->masters->all() as $record) {
            $fields = $this->fields($record);
            $name = self::string($fields, 'name');
            $own = $supervisors[$name] ?? [];
            usort($own, static fn (SupervisorDto $first, SupervisorDto $second): int => $first->name <=> $second->name);
            $environment = $fields['environment'] ?? null;

            $masters[] = new MasterSupervisorDto(
                name: $name,
                environment: is_string($environment) ? $environment : null,
                status: self::string($fields, 'status'),
                processes: array_sum(array_map(static fn (SupervisorDto $supervisor): int => array_sum($supervisor->processes), $own)),
                // The clocks of the servers Horizon runs on can run ahead of this one.
                secondsSinceHeartbeat: isset($heartbeats[$name]) ? max(0, CarbonImmutable::now()->getTimestamp() - $heartbeats[$name]) : null,
                supervisors: $own,
            );
        }

        usort($masters, static fn (MasterSupervisorDto $first, MasterSupervisorDto $second): int => $first->name <=> $second->name);

        return $masters;
    }

    /**
     * @param  list<MasterSupervisorDto>  $masters
     */
    private function horizonStatus(array $masters): HorizonStatusEnum
    {
        if ($masters === []) {
            return HorizonStatusEnum::Inactive;
        }

        foreach ($masters as $master) {
            if ($master->status !== HorizonStatusEnum::Paused->value) {
                return HorizonStatusEnum::Running;
            }
        }

        return HorizonStatusEnum::Paused;
    }

    /**
     * @param  array<array-key, mixed>  $queue
     */
    private function queueWorkload(array $queue): QueueWorkloadDto
    {
        $splitQueues = $queue['split_queues'] ?? null;

        return new QueueWorkloadDto(
            queue: self::string($queue, 'name'),
            length: self::integer($queue['length'] ?? null),
            waitSeconds: self::integer($queue['wait'] ?? null),
            processes: self::integer($queue['processes'] ?? null),
            splitQueues: is_array($splitQueues) ? array_map(static function (mixed $split): SplitQueueDto {
                $fields = is_array($split) ? $split : [];

                return new SplitQueueDto(self::string($fields, 'name'), self::integer($fields['length'] ?? null), self::integer($fields['wait'] ?? null));
            }, array_values($splitQueues)) : null,
        );
    }

    /**
     * Never the payload of the job beyond its tags: its data holds the arguments of the job.
     *
     * @param  array<array-key, mixed>  $fields
     */
    private function failedJob(array $fields): FailedJobDto
    {
        $payload = json_decode(self::string($fields, 'payload'), true);
        $tags = is_array($payload) && is_array($payload['tags'] ?? null) ? $payload['tags'] : [];
        $name = $fields['name'] ?? null;
        $connection = $fields['connection'] ?? null;
        $queue = $fields['queue'] ?? null;
        $failedAt = $fields['failed_at'] ?? null;
        $exception = $fields['exception'] ?? null;

        return new FailedJobDto(
            id: self::string($fields, 'id'),
            name: is_string($name) ? $this->logRedactionService->redact($name) : null,
            connection: is_string($connection) ? $connection : null,
            queue: is_string($queue) ? $queue : null,
            failedAt: is_numeric($failedAt) ? $this->time((int) $failedAt) : null,
            tags: array_values(array_map(fn (mixed $tag): string => $this->logRedactionService->redactTag(is_scalar($tag) ? (string) $tag : ''), $tags)),
            exception: is_string($exception) ? $this->monologRecordService->shortenException($exception) : null,
        );
    }

    /**
     * @param  list<FailedJobDto>  $jobs
     */
    private function failedPage(int $limit, array $jobs, ?int $next): FailedJobsDto
    {
        return new FailedJobsDto(
            meta: $this->meta(QueuesViewEnum::Failed),
            total: self::integer($this->jobs->countFailed()),
            jobs: $jobs,
            nextCursor: $next,
            note: sprintf(self::FAILED_NOTE, $this->monologRecordService->shorteningNote(), $limit, number_format($this->limits->pageCharacters)),
        );
    }

    /**
     * @param  array<array-key, mixed>  $snapshots
     * @return list<MetricsSnapshotDto>
     */
    private function snapshots(array $snapshots): array
    {
        return array_values(array_map(function (mixed $snapshot): MetricsSnapshotDto {
            $fields = $this->fields($snapshot);
            $throughput = $fields['throughput'] ?? null;
            $wait = $fields['wait'] ?? null;

            return new MetricsSnapshotDto(
                time: $this->time(self::integer($fields['time'] ?? null)),
                throughput: is_numeric($throughput) ? (int) $throughput : null,
                runtimeMs: $this->milliseconds($fields['runtime'] ?? null),
                waitSeconds: is_numeric($wait) ? (int) $wait : null,
            );
        }, $snapshots));
    }

    private function configured(string $key, int $default): int
    {
        $value = $this->config->get($key);

        return is_numeric($value) ? (int) $value : $default;
    }

    private function time(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp, date_default_timezone_get())->format('Y-m-d H:i:s');
    }

    /**
     * The jobs that ran over the snapshots Horizon keeps and since the last one.
     */
    private static function ran(MeasuredMetricsDto $measured): int
    {
        return $measured->throughput + array_sum(array_map(static fn (MetricsSnapshotDto $snapshot): int => $snapshot->throughput ?? 0, $measured->snapshots));
    }

    /**
     * Horizon hands its records over as objects of the fields it stores in Redis.
     *
     * @return array<array-key, mixed>
     */
    private function fields(mixed $record): array
    {
        return is_object($record) ? get_object_vars($record) : [];
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    private static function string(array $fields, string $key): string
    {
        $value = $fields[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Horizon counts some of its numbers with round(), so they come as floats.
     */
    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function milliseconds(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    /**
     * @return array<array-key, int>
     */
    private function processes(mixed $processes): array
    {
        return array_map(self::integer(...), is_array($processes) ? $processes : []);
    }

    /**
     * @return list<string>
     */
    private function names(mixed $names): array
    {
        return array_values(array_filter(is_array($names) ? $names : [], is_string(...)));
    }
}
