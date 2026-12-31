<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobGroupDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobGroupsDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobPeriodMetaDto;
use Fkrzski\LaravelMcpOps\Dto\Queues\FailedJobQueryDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Enums\Queues\FailedJobDriverEnum;
use Fkrzski\LaravelMcpOps\Enums\Queues\FailedJobSortEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Fkrzski\LaravelMcpOps\Services\Queues\FailedJobGroupService;
use Fkrzski\LaravelMcpOps\Services\Queues\FailedJobStoreService;
use Fkrzski\LaravelMcpOps\Support\Logs\LogLimits;
use Fkrzski\LaravelMcpOps\Support\Logs\MessageSummary;
use Fkrzski\LaravelMcpOps\Support\Queues\FailedJobConfig;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;

mutates(FailedJobGroupService::class);

beforeEach(function (): void {
    useFailedJobsTable();
});

function groupFailedJobs(
    string $from = '2026-12-30',
    ?string $until = null,
    ?LogPeriod $period = null,
    FailedJobSortEnum $sort = FailedJobSortEnum::Count,
    int $limit = 10,
    ?LogLimits $limits = null,
    ?LogRedactionService $redaction = null,
): FailedJobGroupsDto {
    $limits ??= logLimits();
    $redaction ??= new LogRedactionService(MaskEnum::cases(), []);

    return new FailedJobGroupService(
        app(FailedJobStoreService::class),
        monologRecordService($limits, $redaction),
        $redaction,
        new MessageSummary($redaction, $limits, '/app'),
        app(FailedJobConfig::class),
        $limits,
    )->groups(new FailedJobQueryDto($period ?? LogPeriod::fromInput($from, $until ?? $from), $sort, $limit));
}

/**
 * The job, class, location and count of each group, in order.
 *
 * @return list<array{string|null, string|null, string|null, int}>
 */
function failedJobGroupKeys(FailedJobGroupsDto $result): array
{
    return array_map(static fn (FailedJobGroupDto $group): array => [$group->job, $group->class, $group->location, $group->count], $result->groups);
}

it('groups the jobs that failed with the same exception at the same place', function (): void {
    storeFailedJob('2026-12-30 10:00:00', 'App\Jobs\SyncOrders', printedException(message: 'Connection refused'));
    storeFailedJob('2026-12-30 10:00:01', 'App\Jobs\SyncOrders', printedException(message: 'cURL error 28: Operation timed out after 30003 milliseconds'));
    storeFailedJob('2026-12-30 10:00:02', 'App\Jobs\SyncOrders', printedException(ConnectionException::class));
    storeFailedJob('2026-12-30 10:00:03', 'App\Jobs\SyncOrders', printedException(thrownAt: '/app/app/Services/OrderClient.php:88'));
    storeFailedJob('2026-12-30 10:00:04', 'App\Jobs\SyncStock');

    $result = groupFailedJobs();

    expect(failedJobGroupKeys($result))->toBe([
        ['App\Jobs\SyncOrders', 'RuntimeException', 'app/Services/OrderClient.php:41', 2],
        ['App\Jobs\SyncStock', 'RuntimeException', 'app/Services/OrderClient.php:41', 1],
        ['App\Jobs\SyncOrders', 'RuntimeException', 'app/Services/OrderClient.php:88', 1],
        ['App\Jobs\SyncOrders', ConnectionException::class, 'app/Services/OrderClient.php:41', 1],
    ])
        ->and($result->totalGroups)->toBe(4)
        ->and($result->groups[0]->message)->toBe('cURL error [number]: Operation timed out after [number] milliseconds');
});

it('groups an exception that only passed through vendor by its message', function (): void {
    $exception = static fn (string $message): string => printedException(MaxAttemptsExceededException::class, $message, '/app/vendor/laravel/framework/src/Illuminate/Queue/Worker.php:812', ['/app/artisan(16): Illuminate\Foundation\Application->handleCommand()']);
    storeFailedJob('2026-12-30 10:00:00', exception: $exception('App\Jobs\SyncOrders has been attempted too many times.'));
    storeFailedJob('2026-12-30 10:00:01', exception: $exception('App\Jobs\SyncOrders has been attempted too many times.'));
    storeFailedJob('2026-12-30 10:00:02', exception: $exception('App\Jobs\SyncOrders was released too often.'));

    expect(array_map(static fn (FailedJobGroupDto $group): array => [$group->message, $group->location, $group->count], groupFailedJobs()->groups))->toBe([
        ['App\Jobs\SyncOrders has been attempted too many times.', null, 2],
        ['App\Jobs\SyncOrders was released too often.', null, 1],
    ]);
});

it('groups by the exception thrown last and leaves its causes to the sample', function (): void {
    $cause = printedException('PDOException', 'Server has gone away', '/app/app/Database/Connector.php:9');
    storeFailedJob('2026-12-30 10:00:00', exception: printedException(QueryException::class, 'Server has gone away', '/app/app/Services/OrderClient.php:52', cause: $cause));

    $group = groupFailedJobs()->groups[0];

    expect($group)->class->toBe(QueryException::class)->location->toBe('app/Services/OrderClient.php:52')
        ->and($group->sample)->toStartWith('PDOException: Server has gone away')->toContain('Next '.QueryException::class);
});

it('groups an exception it cannot read by its first line', function (): void {
    storeFailedJob('2026-12-30 10:00:00', exception: "Order 41 of jane@example.com\nwas lost");
    storeFailedJob('2026-12-30 10:00:01', exception: "Order 42 of jane@example.com\nwas late");

    expect(groupFailedJobs()->groups)->toHaveCount(1)
        ->and(groupFailedJobs()->groups[0])->class->toBeNull()->location->toBeNull()->message->toBe('Order [number] of [email]')->count->toBe(2);
});

it('groups the jobs whose name it cannot read under none', function (): void {
    storeFailedJob('2026-12-30 10:00:00', payload: 'no JSON of jane@example.com');

    expect(groupFailedJobs()->groups[0]->job)->toBeNull();
});

it('counts the jobs of the period per day, oldest first, with the first and last one', function (): void {
    foreach (['2026-12-27 23:59:59', '2026-12-28 00:00:00', '2026-12-28 09:00:00', '2026-12-30 23:59:59', '2026-12-31 00:00:00'] as $failedAt) {
        storeFailedJob($failedAt);
    }

    expect(groupFailedJobs(from: '2026-12-28', until: '2026-12-30')->groups[0])
        ->count->toBe(3)
        ->perDay->toBe(['2026-12-28' => 2, '2026-12-30' => 1])
        ->perHour->toBeNull()
        ->firstSeen->toBe('2026-12-28 00:00:00')
        ->lastSeen->toBe('2026-12-30 23:59:59');
});

it('counts the jobs of a one-day period per hour, oldest first', function (): void {
    foreach (['2026-12-30 09:59:59', '2026-12-30 10:00:00', '2026-12-30 10:30:00'] as $failedAt) {
        storeFailedJob($failedAt);
    }

    expect(groupFailedJobs()->groups[0]->perHour)->toBe(['09' => 1, '10' => 2]);
});

it('counts the jobs of each queue, most first', function (): void {
    foreach (['mails', 'default', 'default', 'tenant-acme'] as $second => $queue) {
        storeFailedJob('2026-12-30 10:00:0'.$second, queue: $queue);
    }

    expect(groupFailedJobs(redaction: new LogRedactionService(MaskEnum::cases(), ['~acme~' => '[client]']))->groups[0]->queues)
        ->toBe(['redis:default' => 2, 'redis:tenant-[client]' => 1, 'redis:mails' => 1]);
});

it('names the newest five jobs of a group', function (): void {
    foreach (range(1, 6) as $second) {
        storeFailedJob('2026-12-30 10:00:0'.$second, uuid: 'uuid-'.$second);
    }

    expect(groupFailedJobs()->groups[0]->newestIds)->toBe(['uuid-6', 'uuid-5', 'uuid-4', 'uuid-3', 'uuid-2']);
});

it('sorts the groups by count or by their newest job', function (FailedJobSortEnum $sort, array $jobs): void {
    foreach (['SyncOrders', 'SyncOrders', 'SendInvoices', 'PruneCarts'] as $second => $job) {
        storeFailedJob('2026-12-30 10:00:0'.$second, $job);
    }

    expect(array_map(static fn (FailedJobGroupDto $group): ?string => $group->job, groupFailedJobs(sort: $sort)->groups))->toBe($jobs);
})->with([
    'count, ties newest first' => [FailedJobSortEnum::Count, ['SyncOrders', 'PruneCarts', 'SendInvoices']],
    'last seen' => [FailedJobSortEnum::LastSeen, ['PruneCarts', 'SendInvoices', 'SyncOrders']],
]);

it('lists at most limit groups and tells how many there are', function (): void {
    foreach (['SyncOrders', 'SendInvoices', 'PruneCarts'] as $job) {
        storeFailedJob('2026-12-30 10:00:00', $job);
    }

    $result = groupFailedJobs(limit: 2);

    expect($result->groups)->toHaveCount(2)
        ->and($result->totalGroups)->toBe(3);
});

it('masks the job, the class, the message, the location and the sample', function (): void {
    storeFailedJob('2026-12-30 10:00:00', 'App\Jobs\SyncAcme', printedException('App\AcmeException', 'Mail to jane42@example.com failed for https://api.example.com/?token=SECRET123', '/app/app/Clients/Acme.php:7', ["/app/app/Jobs/SyncAcme.php(12): App\\Clients\\Acme->send('jane42')"]));

    $group = groupFailedJobs(redaction: new LogRedactionService(MaskEnum::cases(), ['~Acme~' => '[client]']))->groups[0];

    expect($group)
        ->job->toBe('App\Jobs\Sync[client]')
        ->class->toBe('App\[client]Exception')
        ->location->toBe('app/Clients/[client].php:7')
        ->message->toBe('Mail to [email] failed for https://api.example.com/?token=[secret]')
        ->sample->toBe("App\\[client]Exception: Mail to [email] failed for https://api.example.com/?token=[secret] in /app/app/Clients/[client].php:7\nStack trace:\n#0 /app/app/Jobs/Sync[client].php(12): App\\Clients\\[client]->send('…')");
});

it('leaves out the samples that no longer fit the page, but keeps their groups', function (): void {
    storeFailedJob('2026-12-30 10:00:00', 'A', 'Short');
    storeFailedJob('2026-12-30 10:00:01', 'B', 'Longer');
    storeFailedJob('2026-12-30 10:00:02', 'C', 'Small');

    $samples = static fn (int $pageCharacters): array => array_map(static fn (FailedJobGroupDto $group): ?string => $group->sample, groupFailedJobs(sort: FailedJobSortEnum::LastSeen, limits: logLimits(pageCharacters: $pageCharacters))->groups);

    // One character more than the page has left, while the last sample fills it exactly.
    expect($samples(10))->toBe(['Small', null, 'Short'])
        ->and($samples(1))->toBe(['Small', null, null]);
});

it('stops at scan_bytes and tells how far back it read', function (int $scanBytes, int $count, bool $incomplete, ?string $readBackTo): void {
    // Each takes 10 bytes.
    foreach (['2026-12-29 10:00:00', '2026-12-30 10:00:00', '2026-12-30 11:00:00', '2026-12-30 12:00:00'] as $failedAt) {
        storeFailedJob($failedAt, exception: 'Failed', payload: 'none');
    }

    $result = groupFailedJobs(limits: logLimits(scanBytes: $scanBytes));

    expect($result->groups[0]->count)->toBe($count)
        ->and($result->meta)->incomplete->toBe($incomplete)->readBackTo->toBe($readBackTo);
})->with([
    'after the first job' => [1, 1, true, '2026-12-30 12:00:00'],
    'after the job that spends it' => [20, 2, true, '2026-12-30 11:00:00'],
    'a byte short of it' => [21, 3, false, null],
    'at the last job of the period' => [30, 3, false, null],
]);

it('spends no scan_bytes on the jobs after the period', function (): void {
    storeFailedJob('2026-12-29 10:00:00', exception: 'Failed', payload: 'none');
    storeFailedJob('2026-12-30 10:00:00', exception: str_repeat('x', 5_000));

    expect(groupFailedJobs(from: '2026-12-29', limits: logLimits(scanBytes: 10)))
        ->totalGroups->toBe(1)
        ->meta->incomplete->toBeFalse();
});

it('reads no chunk past scan_bytes', function (): void {
    foreach (range(0, FailedJobStoreService::CHUNK) as $index) {
        storeFailedJob('2026-12-30 10:00:00', 'Job '.$index);
    }

    DB::connection('failed')->enableQueryLog();

    expect(groupFailedJobs(limits: logLimits(scanBytes: 1))->totalGroups)->toBe(1)
        // The oldest day and the first chunk.
        ->and(DB::connection('failed')->getQueryLog())->toHaveCount(2);
});

it('reads no chunk past the first job older than the period', function (): void {
    foreach (range(1, FailedJobStoreService::CHUNK) as $index) {
        storeFailedJob('2026-12-29 10:00:00', 'Job '.$index);
    }

    storeFailedJob('2026-12-30 10:00:00');
    DB::connection('failed')->enableQueryLog();

    expect(groupFailedJobs()->groups)->toHaveCount(1)
        // The oldest day and the first chunk.
        ->and(DB::connection('failed')->getQueryLog())->toHaveCount(2);
});

it('tells the store, the period, its oldest day and the masks applied', function (): void {
    storeFailedJob('2026-11-02 10:00:00');
    storeFailedJob('2026-12-30 10:00:00');

    expect(groupFailedJobs(from: '2026-12-29', until: '2026-12-30', redaction: new LogRedactionService([MaskEnum::Secrets, MaskEnum::Emails], ['~order-\d+~' => '[order]']))->meta)
        ->toEqual(new FailedJobPeriodMetaDto(FailedJobDriverEnum::DatabaseUuids, '2026-12-29', '2026-12-30', '2026-11-02', ['secrets', 'emails'], 1, incomplete: false, readBackTo: null));
});

it('reads back to the oldest day without a first day', function (): void {
    $this->travelTo('2026-12-31 12:00:00');

    expect(groupFailedJobs(period: LogPeriod::wholeLog())->meta)->from->toBe('2026-12-31')->oldestDay->toBeNull();

    storeFailedJob('2026-11-02 10:00:00');
    storeFailedJob('2026-12-30 10:00:00');

    $result = groupFailedJobs(period: LogPeriod::wholeLog());

    expect($result->meta)->from->toBe('2026-11-02')->until->toBe('2026-12-31')
        ->and($result->groups[0]->count)->toBe(2);
});

it('names the configured limits in its note', function (): void {
    expect(groupFailedJobs(limits: logLimits(pageCharacters: 12_345, scanBytes: 1024 ** 3, lineCharacters: 1_234))->note)
        ->toContain('cut at 1,234 characters')
        ->toContain('the IDs of the newest 5,')
        ->toContain('once the samples hold about 12,345 characters')
        ->toContain('stops after reading 1024 MB')
        ->toContain('one that was retried, forgotten or pruned has left it')
        ->toContain('The arguments of a job never leave the application.');
});
