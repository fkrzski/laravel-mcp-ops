<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Enums\Queues\FailedJobDriverEnum;
use Fkrzski\LaravelMcpOps\Support\Queues\FailedJobConfig;
use Illuminate\Queue\Failed\DatabaseFailedJobProvider;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FileFailedJobProvider;
use Illuminate\Queue\Failed\NullFailedJobProvider;

mutates(FailedJobConfig::class);

it('takes the driver Laravel takes', function (array $failed, ?FailedJobDriverEnum $driver, string $provider): void {
    config(['queue.failed' => $failed]);

    expect(FailedJobConfig::fromConfig($failed)->driver)->toBe($driver)
        ->and(app('queue.failer')::class)->toBe($provider);
})->with([
    'database-uuids' => [['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs'], FailedJobDriverEnum::DatabaseUuids, DatabaseUuidFailedJobProvider::class],
    'database' => [['driver' => 'database', 'database' => 'mysql', 'table' => 'failed_jobs'], FailedJobDriverEnum::Database, DatabaseFailedJobProvider::class],
    'a table without a driver' => [['database' => 'mysql', 'table' => 'failed_jobs'], FailedJobDriverEnum::Database, DatabaseFailedJobProvider::class],
    'a driver it does not know' => [['driver' => 'mongodb', 'database' => 'mysql', 'table' => 'failed_jobs'], FailedJobDriverEnum::Database, DatabaseFailedJobProvider::class],
    'database without a table' => [['driver' => 'database'], null, NullFailedJobProvider::class],
    'file' => [['driver' => 'file'], FailedJobDriverEnum::File, FileFailedJobProvider::class],
    'null as a string' => [['driver' => 'null', 'table' => 'failed_jobs'], null, NullFailedJobProvider::class],
    'null' => [['driver' => null, 'database' => 'mysql', 'table' => 'failed_jobs'], null, NullFailedJobProvider::class],
    'nothing' => [[], null, NullFailedJobProvider::class],
]);

it('leaves dynamodb out', function (): void {
    expect(FailedJobConfig::fromConfig(['driver' => 'dynamodb', 'table' => 'failed_jobs'])->driver)->toBeNull();
});

it('takes the connection and the table', function (array $failed, ?string $connection, string $table): void {
    expect(FailedJobConfig::fromConfig($failed))->connection->toBe($connection)->table->toBe($table);
})->with([
    'both' => [['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs'], 'mysql', 'failed_jobs'],
    'the default connection' => [['driver' => 'database-uuids', 'database' => null, 'table' => 'failures'], null, 'failures'],
    'no table' => [['driver' => 'file'], null, ''],
]);
