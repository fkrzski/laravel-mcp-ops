<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Queues\StoredFailedJobDto;
use Fkrzski\LaravelMcpOps\Services\Queues\FailedJobStoreService;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\FileFailedJobProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

mutates(FailedJobStoreService::class);

beforeEach(function (): void {
    $this->directory = logDirectory();
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

function useFailedJobsStore(string $driver, string $directory): void
{
    if ($driver === 'file') {
        config(['queue.failed' => ['driver' => 'file', 'path' => $directory.'/failed-jobs.json']]);
    } else {
        useFailedJobsTable($driver);
    }
}

/**
 * @return list<StoredFailedJobDto>
 */
function failedJobsBefore(string $before = '2026-12-31'): array
{
    return iterator_to_array(app(FailedJobStoreService::class)->failedBefore(CarbonImmutable::parse($before)), preserve_keys: false);
}

dataset('stores of failed jobs', ['database-uuids', 'database', 'file']);

it('reads the jobs that failed before a time, newest first', function (string $driver): void {
    useFailedJobsStore($driver, $this->directory);
    storeFailedJob('2026-12-29 23:59:59', 'App\Jobs\SyncOrders');
    storeFailedJob('2026-12-30 23:59:59', 'App\Jobs\SendInvoices', printedException('LogicException'), 'mails');
    storeFailedJob('2026-12-31 00:00:00', 'App\Jobs\PruneCarts');

    $jobs = failedJobsBefore();

    expect(array_map(static fn (StoredFailedJobDto $job): array => [$job->name, $job->connection, $job->queue, $job->exception, $job->failedAt], $jobs))->toBe([
        ['App\Jobs\SendInvoices', 'redis', 'mails', printedException('LogicException'), '2026-12-30 23:59:59'],
        ['App\Jobs\SyncOrders', 'redis', 'default', printedException(), '2026-12-29 23:59:59'],
    ]);
})->with('stores of failed jobs');

it('reads what the providers of Laravel write', function (string $driver, string $provider): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 18:44:51'));
    useFailedJobsStore($driver, $this->directory);
    $failer = app(FailedJobProviderInterface::class);
    $failer->log('redis', 'default', (string) json_encode(['uuid' => '0b8e3f0a-6f0e-4d5e-9a55-0f6f2c1f7a11', 'displayName' => 'App\Jobs\SyncOrders']), new RuntimeException('Orders timed out'));

    expect($failer::class)->toBe($provider)
        ->and(failedJobsBefore()[0])
        ->id->toBe('0b8e3f0a-6f0e-4d5e-9a55-0f6f2c1f7a11')
        ->name->toBe('App\Jobs\SyncOrders')
        ->failedAt->toBe('2026-12-30 18:44:51')
        ->exception->toStartWith('RuntimeException: Orders timed out in '.__FILE__);
})->with([
    'database-uuids' => ['database-uuids', DatabaseUuidFailedJobProvider::class],
    'file' => ['file', FileFailedJobProvider::class],
]);

it('takes the ID queue:retry takes', function (string $driver, string $id): void {
    useFailedJobsStore($driver, $this->directory);
    storeFailedJob('2026-12-30 10:00:00', uuid: '0b8e3f0a-6f0e-4d5e-9a55-0f6f2c1f7a11');

    expect(failedJobsBefore()[0]->id)->toBe($id)
        ->and(app(FailedJobProviderInterface::class)->find($id))->not->toBeNull();
})->with([
    'database-uuids' => ['database-uuids', '0b8e3f0a-6f0e-4d5e-9a55-0f6f2c1f7a11'],
    'database' => ['database', '1'],
    'file' => ['file', '0b8e3f0a-6f0e-4d5e-9a55-0f6f2c1f7a11'],
]);

it('reads the display name of a payload', function (string $payload, ?string $name): void {
    useFailedJobsTable();
    storeFailedJob('2026-12-30 10:00:00', payload: $payload);

    expect(failedJobsBefore()[0]->name)->toBe($name);
})->with([
    'after other fields' => ['{"uuid":"a","maxTries":3,"backoff":null,"displayName":"App\\\\Jobs\\\\SyncOrders","data":{}}', 'App\Jobs\SyncOrders'],
    'as the first field' => ['{"displayName":"App\\\\Jobs\\\\SyncOrders"}', 'App\Jobs\SyncOrders'],
    'with whitespace' => ["  {\n  \"uuid\" : \"a\" ,\n  \"maxTries\" : 3 ,\n  \"displayName\" : \"Sync\"\n}", 'Sync'],
    'with escapes' => ['{"uuid":"a \\"b\\", c","displayName":"Sync \\"orders\\" \u017c"}', 'Sync "orders" ż'],
    'cut off after the name' => ['{"uuid":"a","displayName":"Sync","data":{"comm', 'Sync'],
    'cut off in the name' => ['{"uuid":"a","displayName":"Syn', null],
    'without a name' => ['{"uuid":"a","data":{"displayName":"jane@example.com"}}', null],
    'null as the name' => ['{"displayName":null,"data":{"displayName":"jane@example.com"}}', null],
    'after an argument' => ['{"data":["jane@example.com"],"displayName":"Sync"}', null],
    'in a value' => ['{"uuid":"\\"displayName\\":\\"jane@example.com\\""}', null],
    'no string' => ['{"displayName":42}', null],
    'an invalid escape' => ['{"displayName":"\\x"}', null],
    'no JSON' => ['displayName', null],
    'empty' => ['', null],
]);

it('loads no more of a payload than the start of it, which holds the name', function (): void {
    useFailedJobsTable();
    storeFailedJob('2026-12-30 10:00:00', exception: 'Failed', payload: '{"displayName":"Sync","data":"'.str_repeat('x', 5_000).'"}');

    expect(failedJobsBefore()[0])->name->toBe('Sync')->bytes->toBe(1_000 + strlen('Failed'));
});

it('reads the table in chunks, each only once it is asked for', function (): void {
    useFailedJobsTable();

    foreach (range(1, FailedJobStoreService::CHUNK + 1) as $index) {
        storeFailedJob('2026-12-30 10:00:00', 'Job '.$index);
    }

    DB::connection('failed')->enableQueryLog();
    $jobs = app(FailedJobStoreService::class)->failedBefore(CarbonImmutable::parse('2026-12-31'));

    expect($jobs->current()->name)->toBe('Job 51')
        ->and(DB::connection('failed')->getQueryLog())->toHaveCount(1)
        ->and(data_get(DB::connection('failed')->getRawQueryLog(), '0.raw_query'))->toBe('select "id", "connection", "queue", "exception", "failed_at", "uuid", substring(payload, 1, 1000) as payload from "failed_jobs" where "failed_at" < \'2026-12-31 00:00:00\' and "id" is not null order by "id" desc limit 50')
        ->and(iterator_to_array($jobs, preserve_keys: false))->toHaveCount(51)
        ->and(DB::connection('failed')->getQueryLog())->toHaveCount(2);
});

it('leaves out the fractions of a second a database keeps', function (): void {
    useFailedJobsTable();
    storeFailedJob('2026-12-30 10:00:00.123');

    expect(failedJobsBefore()[0]->failedAt)->toBe('2026-12-30 10:00:00');
});

it('tells the day the oldest job failed', function (string $driver): void {
    useFailedJobsStore($driver, $this->directory);

    expect(app(FailedJobStoreService::class)->oldestDay())->toBeNull();

    storeFailedJob('2026-11-02 10:00:00');
    storeFailedJob('2026-12-30 10:00:00');

    expect(app(FailedJobStoreService::class)->oldestDay())->toBe('2026-11-02');
})->with('stores of failed jobs');

it('reads a record of the file that lacks fields', function (): void {
    useFailedJobsStore('file', $this->directory);
    File::put($this->directory.'/failed-jobs.json', '[{"failed_at":"2026-12-30 10:00:00","queue":["mails"]}]');

    expect(failedJobsBefore())->toEqual([new StoredFailedJobDto('', null, '', '', '', '2026-12-30 10:00:00', 0)]);
});
