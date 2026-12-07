<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\HorizonRetentionDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\MasterSupervisorDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\MeasuredMetricsDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\MetricsSnapshotDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\QueuesMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\QueueWorkloadDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\SplitQueueDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\SupervisorDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Enums\Queues\HorizonStatusEnum;
use Fkrzski\LaravelMcpOps\Enums\Queues\QueuesViewEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Queues\QueueService;
use Laravel\Horizon\Contracts\MetricsRepository;
use Mockery\MockInterface;

mutates(QueueService::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00'));
    app()->instance(LogRedactionService::class, new LogRedactionService(MaskEnum::cases(), ['~steam:\d+~' => 'steam:[steam-id]']));
});

describe('status', function (): void {
    it('tells each running master supervisor with its supervisors, processes and heartbeat, by name', function (): void {
        $status = fakeHorizon(
            masters: [masterRecord('web-b'), masterRecord('web-a', environment: null)],
            supervisors: [
                supervisorRecord('web-a', 'tracking', ['redis:tracking' => 2]),
                supervisorRecord('web-b', 'mails', ['redis:mails' => 1, 'redis:syp' => '1'], status: 'paused'),
                supervisorRecord('web-a', 'mails', ['redis:mails' => 1]),
                // Its master stopped sending heartbeats.
                supervisorRecord('web-gone', 'tracking', ['redis:tracking' => 4]),
            ],
            heartbeats: ['web-b' => 1793880000, 'web-a' => 1793879997],
        )->status();

        expect($status->masters)->toEqual([
            new MasterSupervisorDto('web-a', environment: null, status: 'running', processes: 3, secondsSinceHeartbeat: 3, supervisors: [
                new SupervisorDto('web-a:mails', 'running', ['redis:mails' => 1]),
                new SupervisorDto('web-a:tracking', 'running', ['redis:tracking' => 2]),
            ]),
            new MasterSupervisorDto('web-b', environment: 'production', status: 'running', processes: 2, secondsSinceHeartbeat: 0, supervisors: [
                new SupervisorDto('web-b:mails', 'paused', ['redis:mails' => 1, 'redis:syp' => 1]),
            ]),
        ])
            // toEqual() would take the string count of Horizon for a number.
            ->and($status->masters[1]->supervisors[0]->processes)->toBe(['redis:mails' => 1, 'redis:syp' => 1])
            ->and($status->status)->toBe(HorizonStatusEnum::Running)
            ->and($status->lastHeartbeatAt)->toBe('2026-11-05 12:00:00');
    });

    it('leaves a master without supervisors or processes at none', function (): void {
        $status = fakeHorizon(
            masters: [masterRecord('web-a')],
            supervisors: [supervisorRecord('web-a', 'tracking', processes: null)],
        )->status();

        expect($status->masters)->toEqual([
            new MasterSupervisorDto('web-a', 'production', 'running', processes: 0, secondsSinceHeartbeat: null, supervisors: [new SupervisorDto('web-a:tracking', 'running', [])]),
        ]);
    });

    it('never counts a heartbeat from a clock ahead of this one as in the future', function (): void {
        $status = fakeHorizon(masters: [masterRecord('web-a')], heartbeats: ['web-a' => 1793880009])->status();

        expect($status->masters[0]->secondsSinceHeartbeat)->toBe(0);
    });

    it('tells the state of Horizon from its master supervisors', function (HorizonStatusEnum $state, string ...$statuses): void {
        $masters = array_map(static fn (string $status): object => masterRecord('web-'.$status, $status), $statuses);

        expect(fakeHorizon(masters: $masters)->status()->status)->toBe($state);
    })->with([
        'none' => [HorizonStatusEnum::Inactive],
        'all paused' => [HorizonStatusEnum::Paused, 'paused', 'paused'],
        'one running' => [HorizonStatusEnum::Running, 'paused', 'running'],
        'the first running' => [HorizonStatusEnum::Running, 'running', 'paused'],
    ]);

    it('tells since when an inactive Horizon stopped, by the newest heartbeat it left', function (): void {
        $status = fakeHorizon(heartbeats: ['web-a' => 1793866000, 'web-b' => 1793869600])->status();

        expect($status)->toHaveProperties(['status' => HorizonStatusEnum::Inactive, 'masters' => [], 'lastHeartbeatAt' => '2026-11-05 09:06:40']);
    });

    it('tells no heartbeat when Horizon left none', function (): void {
        expect(fakeHorizon()->status()->lastHeartbeatAt)->toBeNull();
    });

    it('tells the jobs ready in each queue, how long they wait and the processes that work it', function (): void {
        // Keyed as the records they were filtered from, which an answer lists in order.
        $status = fakeHorizon(workload: [
            3 => ['name' => 'tracking', 'length' => 12, 'wait' => 34.0, 'processes' => 2, 'split_queues' => null],
            7 => ['name' => 'high,default', 'length' => 5, 'wait' => 9.0, 'processes' => 1, 'split_queues' => [
                'high' => ['name' => 'high', 'length' => 2, 'wait' => 3.0],
                'default' => ['name' => 'default', 'length' => 3, 'wait' => 9.0],
            ]],
            9 => ['name' => 'syp', 'length' => 0, 'wait' => 0, 'processes' => 0, 'split_queues' => ['broken']],
        ])->status();

        expect($status->workload)->toEqual([
            new QueueWorkloadDto('tracking', length: 12, waitSeconds: 34, processes: 2, splitQueues: null),
            new QueueWorkloadDto('high,default', length: 5, waitSeconds: 9, processes: 1, splitQueues: [
                new SplitQueueDto('high', length: 2, waitSeconds: 3),
                new SplitQueueDto('default', length: 3, waitSeconds: 9),
            ]),
            new QueueWorkloadDto('syp', length: 0, waitSeconds: 0, processes: 0, splitQueues: [new SplitQueueDto('', 0, 0)]),
        ]);
    });

    it('counts the jobs that failed recently', function (): void {
        expect(fakeHorizon(jobs: failedJobs([], failed: 40, recentlyFailed: 7))->status()->failedJobs)->toBe(7)
            ->and(fakeHorizon()->status()->note)->toContain('read them with view failed');
    });

    it('tells the retention of Horizon and the masks applied', function (): void {
        config(['horizon.trim' => ['failed' => 1440, 'recent_failed' => '60'], 'horizon.metrics.trim_snapshots' => ['job' => 12, 'queue' => 48]]);

        expect(fakeHorizon()->status()->meta)->toEqual(new QueuesMetaDto(
            view: QueuesViewEnum::Status,
            checkedAt: '2026-11-05 12:00:00',
            timezone: 'UTC',
            retention: new HorizonRetentionDto(failedMinutes: 1440, recentFailedMinutes: 60, jobSnapshots: 12, queueSnapshots: 48),
            masks: array_map(static fn (MaskEnum $mask): string => $mask->value, MaskEnum::cases()),
            customMasks: 1,
        ));
    });

    it('keeps the retention Horizon keeps by default', function (array $trim, int $failed, int $recentFailed): void {
        config(['horizon.trim' => $trim, 'horizon.metrics' => null]);

        expect(fakeHorizon()->status()->meta->retention)->toEqual(new HorizonRetentionDto(failedMinutes: $failed, recentFailedMinutes: $recentFailed, jobSnapshots: 24, queueSnapshots: 24));
    })->with([
        'without a config' => [[], 10080, 10080],
        'recent failed as long as failed' => [['failed' => 2880], 2880, 2880],
        'a value that is no number' => [['failed' => 'week', 'recent_failed' => 'day'], 10080, 10080],
    ]);
});

describe('failed', function (): void {
    it('returns a failed job without its arguments, its tags and exception masked', function (): void {
        $job = fakeHorizon(jobs: failedJobs([failedJobRecord(0)], failed: 1))->failed(limit: 10, cursor: null)->jobs[0];

        expect($job)->toEqual(new FailedJobDto(
            id: 'job-0',
            name: 'App\\Jobs\\SendReportJob',
            connection: 'redis',
            queue: 'mails',
            failedAt: '2026-11-05 12:00:00',
            tags: ['App\\Models\\User:[key]', 'steam:[steam-id]'],
            exception: "RuntimeException: Report failed in /app/app/Jobs/SendReportJob.php:31\nStack trace:\n#0 /app/vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php(36): App\\Jobs\\SendReportJob->handle()",
        ))
            ->and(json_encode($job))->not->toContain('jane@example.com')
            ->not->toContain('O:22')
            ->not->toContain('attempts');
    });

    it('leaves out what Horizon did not keep of a job', function (): void {
        $record = failedJobRecord(0, ['id' => 42, 'name' => null, 'connection' => null, 'queue' => false, 'failed_at' => null, 'exception' => null, 'payload' => '{"data":{"user":42},"tags":{"first":7,"second":true,"third":["nested"]}}']);

        expect(fakeHorizon(jobs: failedJobs([$record]))->failed(10, null)->jobs[0])->toEqual(new FailedJobDto('42', null, null, null, null, ['7', '1', ''], null));
    });

    it('leaves the tags out of a payload that holds none', function (mixed $payload): void {
        expect(fakeHorizon(jobs: failedJobs([failedJobRecord(0, ['payload' => $payload])]))->failed(10, null)->jobs[0]->tags)->toBeEmpty();
    })->with([
        'no JSON' => ['not json'],
        'tags that are no list' => ['{"tags":"App\\\\Models\\\\User:42"}'],
        'no payload' => [null],
    ]);

    it('pages through the failed jobs newest first, across the batches Horizon hands over', function (): void {
        $jobs = failedJobs(array_map(failedJobRecord(...), range(0, 4)), batchSize: 2, failed: 5);

        $first = fakeHorizon(jobs: $jobs)->failed(limit: 3, cursor: null);
        $last = fakeHorizon(jobs: $jobs)->failed(limit: 3, cursor: $first->nextCursor);

        expect(array_map(static fn (FailedJobDto $job): string => $job->id, $first->jobs))->toBe(['job-0', 'job-1', 'job-2'])
            ->and($first)->toHaveProperties(['nextCursor' => 2, 'total' => 5])
            ->and(array_map(static fn (FailedJobDto $job): string => $job->id, $last->jobs))->toBe(['job-3', 'job-4'])
            ->and($last->nextCursor)->toBeNull();
    });

    it('ends without a cursor when the page takes the last job Horizon keeps', function (): void {
        $page = fakeHorizon(jobs: failedJobs([failedJobRecord(0), failedJobRecord(1)]))->failed(limit: 2, cursor: null);

        expect($page->jobs)->toHaveCount(2)
            ->and($page->nextCursor)->toBeNull();
    });

    it('keeps a cursor when a full page ends a batch and the next batch holds more', function (): void {
        $page = fakeHorizon(jobs: failedJobs([failedJobRecord(0), failedJobRecord(1), failedJobRecord(2)], batchSize: 2))->failed(limit: 2, cursor: null);

        expect($page->nextCursor)->toBe(1);
    });

    it('ends a page early once its exceptions would pass the character budget, with at least one job', function (int $pageCharacters, int $jobs, ?int $nextCursor): void {
        // 98 characters each.
        $exception = 'RuntimeException: '.str_repeat('x', 80);
        $records = [failedJobRecord(0, ['exception' => $exception]), failedJobRecord(1, ['exception' => $exception]), failedJobRecord(2, ['exception' => null])];

        $page = fakeHorizon(jobs: failedJobs($records), limits: logLimits(pageCharacters: $pageCharacters))->failed(10, null);

        expect($page->jobs)->toHaveCount($jobs)
            ->and($page->nextCursor)->toBe($nextCursor);
    })->with([
        'less than one exception' => [50, 1, 0],
        'one character short of two' => [195, 1, 0],
        'two exactly' => [196, 3, null],
    ]);

    it('returns an empty last page when Horizon keeps no failed job', function (): void {
        $page = fakeHorizon()->failed(10, cursor: 40);

        expect($page)->toHaveProperties(['jobs' => [], 'nextCursor' => null, 'total' => 0])
            ->and($page->meta->view)->toBe(QueuesViewEnum::Failed);
    });

    it('names the limits in its note', function (): void {
        $note = fakeHorizon(limits: logLimits(pageCharacters: 12_000, entryCharacters: 3_000, lineCharacters: 500, frameCharacters: 120))->failed(limit: 7, cursor: null)->note;

        expect($note)->toContain('A line is cut at 500 characters, a stack frame at 120 and an entry at 3,000.', 'at most 7 jobs and about 12,000 characters', 'the key becomes [key] under the user_ids mask');
    });
});

describe('metrics', function (): void {
    it('tells the throughput and runtime of each queue with its snapshots, oldest first', function (): void {
        $metrics = horizonMetrics(queues: [
            'mails' => [3, 812.456, [4 => metricsSnapshot('2026-11-05 10:00', '4', '700.456', 2.0), 9 => metricsSnapshot('2026-11-05 11:00', null, null, 0)]],
            'tracking' => [0, 0.0, []],
        ]);

        expect(fakeHorizon(metrics: $metrics)->metrics(limit: 10))->toHaveProperties([
            'queues' => [
                new MeasuredMetricsDto('mails', throughput: 3, runtimeMs: 812.46, snapshots: [
                    new MetricsSnapshotDto('2026-11-05 10:00:00', throughput: 4, runtimeMs: 700.46, waitSeconds: 2),
                    new MetricsSnapshotDto('2026-11-05 11:00:00', throughput: null, runtimeMs: null, waitSeconds: 0),
                ]),
                new MeasuredMetricsDto('tracking', 0, 0.0, []),
            ],
            'jobs' => [],
            'totalJobs' => 0,
            'lastSnapshotAt' => '2026-11-05 11:00:00',
        ]);
    });

    it('lists the busiest jobs first, over the snapshots and since the last one', function (): void {
        $metrics = horizonMetrics(jobs: [
            'App\\Jobs\\A' => [1, 10.0, [metricsSnapshot('2026-11-05 11:00', 1, 10.0)]],
            'App\\Jobs\\B' => [0, 5.456, [metricsSnapshot('2026-11-05 10:00', 9, 5.0), metricsSnapshot('2026-11-05 11:00', null, null)]],
            'App\\Jobs\\C' => [2, 3.0, []],
            'App\\Jobs\\D' => [5, 1.0, []],
        ]);

        $result = fakeHorizon(metrics: $metrics)->metrics(limit: 3);

        expect(array_map(static fn (MeasuredMetricsDto $job): string => $job->name, $result->jobs))->toBe(['App\\Jobs\\B', 'App\\Jobs\\D', 'App\\Jobs\\A'])
            ->and($result->jobs[0]->runtimeMs)->toBe(5.46)
            ->and($result->jobs[0]->snapshots[0])->toEqual(new MetricsSnapshotDto('2026-11-05 10:00:00', 9, 5.0, waitSeconds: null))
            ->and($result->totalJobs)->toBe(4)
            ->and($result->note)->toContain('jobs lists the 3 busiest of totalJobs');
    });

    it('keeps jobs that ran as often in the order of their names, a snapshot of nothing counting none', function (): void {
        $metrics = horizonMetrics(jobs: ['App\\Jobs\\A' => [2, 1.0, []], 'App\\Jobs\\B' => [2, 1.0, [metricsSnapshot('2026-11-05 11:00', null, null)]], 'App\\Jobs\\C' => [2, 1.0, []]]);

        expect(array_map(static fn (MeasuredMetricsDto $job): string => $job->name, fakeHorizon(metrics: $metrics)->metrics(10)->jobs))->toBe(['App\\Jobs\\A', 'App\\Jobs\\B', 'App\\Jobs\\C']);
    });

    it('tells the newest snapshot of any queue or job', function (): void {
        $metrics = horizonMetrics(
            queues: ['mails' => [0, 0.0, [metricsSnapshot('2026-11-05 09:00', 1, 1.0, 0)]]],
            jobs: ['App\\Jobs\\A' => [0, 0.0, [metricsSnapshot('2026-11-05 10:00', 1, 1.0)]]],
        );

        expect(fakeHorizon(metrics: $metrics)->metrics(10)->lastSnapshotAt)->toBe('2026-11-05 10:00:00');
    });

    it('tells no snapshot while horizon:snapshot never ran', function (): void {
        $metrics = horizonMetrics(queues: ['mails' => [2, 1.0, []]], jobs: ['App\\Jobs\\A' => [2, 1.0, []]]);

        expect(fakeHorizon(metrics: $metrics)->metrics(10))->toHaveProperties(['lastSnapshotAt' => null])
            ->and(fakeHorizon(metrics: $metrics)->metrics(10)->meta->view)->toBe(QueuesViewEnum::Metrics);
    });

    it('masks the names of the jobs and skips one that is no name', function (): void {
        $metrics = horizonMetrics(
            queues: ['mails' => [0, 0.0, []], 'tracking' => [0, 0.0, []]],
            jobs: ['App\\Mail\\Welcome for jane@example.com' => [1, 1.0, []]],
            measuredQueues: ['mails', 7, 'tracking'],
            measuredJobs: ['App\\Mail\\Welcome for jane@example.com', 42],
        );

        $result = fakeHorizon(metrics: $metrics)->metrics(10);

        expect($result->queues)->toEqual([new MeasuredMetricsDto('mails', 0, 0.0, []), new MeasuredMetricsDto('tracking', 0, 0.0, [])])
            ->and($result->totalJobs)->toBe(1)
            ->and($result->jobs[0]->name)->toBe('App\\Mail\\Welcome for [email]');
    });

    it('reads no queue nor job of a repository that answers no list', function (): void {
        /** @var MetricsRepository&MockInterface $metrics */
        $metrics = Mockery::mock(MetricsRepository::class);
        $metrics->shouldReceive('measuredQueues')->andReturn(null);
        $metrics->shouldReceive('measuredJobs')->andReturn('none');

        expect(fakeHorizon(metrics: $metrics)->metrics(10))->toHaveProperties(['queues' => [], 'jobs' => [], 'totalJobs' => 0]);
    });

    it('describes the snapshots in its note', function (): void {
        expect(fakeHorizon(metrics: horizonMetrics())->metrics(10)->note)->toContain('horizon:snapshot', 'meta.retention.jobSnapshots');
    });
});
