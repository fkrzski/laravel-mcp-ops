<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Queues;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Dto\Queues\StoredFailedJobDto;
use Fkrzski\LaravelMcpOps\Enums\Queues\FailedJobDriverEnum;
use Fkrzski\LaravelMcpOps\Support\Queues\FailedJobConfig;
use Generator;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\Failed\FailedJobProviderInterface;

/**
 * Reads the failed jobs the queue workers of Laravel wrote to the store of queue.failed.
 */
final readonly class FailedJobStoreService
{
    public const int CHUNK = 50;

    /** Holds the display name, which Laravel writes first, without loading arguments that can take megabytes. */
    private const int PAYLOAD_CHARACTERS = 1_000;

    /** The name among the first fields, up to one that holds an array or an object: past it, an argument could go by the same key. */
    private const string DISPLAY_NAME = '~^\s*+\{(?:\s*+(?<text>"(?:[^"\\\\]++|\\\\.)*+")\s*+:\s*+(?:(?&text)|[^\s,"\[{}\]]++)\s*+,)*?\s*+"displayName"\s*+:\s*+(?<name>(?&text))~s';

    public function __construct(
        private FailedJobConfig $config,
        private DatabaseManager $database,
        private FailedJobProviderInterface $provider,
    ) {}

    public function oldestDay(): ?string
    {
        if ($this->config->driver === FailedJobDriverEnum::File) {
            $jobs = $this->provider->all();
            $failedAt = $jobs === [] ? null : $this->job(array_last($jobs))->failedAt;
        } else {
            $failedAt = $this->table()->orderBy('id')->value('failed_at');
        }

        return is_string($failedAt) ? substr($failedAt, 0, 10) : null;
    }

    /**
     * The jobs that failed before this time, newest first. The database hands over a chunk at a time, and the next one only once it is asked for.
     *
     * @return Generator<int, StoredFailedJobDto>
     */
    public function failedBefore(CarbonImmutable $before): Generator
    {
        if ($this->config->driver !== FailedJobDriverEnum::File) {
            foreach ($this->rows($before) as $record) {
                yield $this->job($record);
            }

            return;
        }

        $time = $before->format('Y-m-d H:i:s');

        foreach ($this->provider->all() as $record) {
            $job = $this->job($record);

            if ($job->failedAt < $time) {
                yield $job;
            }
        }
    }

    /**
     * @return iterable<object>
     */
    private function rows(CarbonImmutable $before): iterable
    {
        return $this->table()
            ->select(['id', 'connection', 'queue', 'exception', 'failed_at'])
            ->when($this->config->driver === FailedJobDriverEnum::DatabaseUuids, static fn (Builder $query): Builder => $query->addSelect('uuid'))
            ->selectRaw('substring(payload, 1, '.self::PAYLOAD_CHARACTERS.') as payload')
            ->where('failed_at', '<', $before)
            ->lazyByIdDesc(self::CHUNK);
    }

    private function table(): Builder
    {
        return $this->database->connection($this->config->connection)->table($this->config->table);
    }

    private function job(object $record): StoredFailedJobDto
    {
        $fields = get_object_vars($record);
        $payload = $this->string($fields, 'payload');
        $exception = $this->string($fields, 'exception');

        return new StoredFailedJobDto(
            id: $this->string($fields, isset($fields['uuid']) ? 'uuid' : 'id'),
            name: $this->displayName($payload),
            connection: $this->string($fields, 'connection'),
            queue: $this->string($fields, 'queue'),
            exception: $exception,
            // SQL Server and a column with a precision carry fractions of a second.
            failedAt: substr($this->string($fields, 'failed_at'), 0, 19),
            bytes: strlen($payload) + strlen($exception),
        );
    }

    /**
     * Not by decoding the payload, whose end is cut off.
     */
    private function displayName(string $payload): ?string
    {
        if (preg_match(self::DISPLAY_NAME, $payload, $match) !== 1) {
            return null;
        }

        $name = json_decode($match['name']);

        return is_string($name) ? $name : null;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    private function string(array $fields, string $key): string
    {
        $value = $fields[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}
