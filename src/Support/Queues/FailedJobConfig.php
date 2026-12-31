<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Queues;

use Fkrzski\LaravelMcpOps\Enums\Queues\FailedJobDriverEnum;

/**
 * The store of failed jobs as queue.failed names it.
 */
final readonly class FailedJobConfig
{
    /**
     * @param  FailedJobDriverEnum|null  $driver  Null for a store the failed-jobs tool cannot read, which hides the tool.
     * @param  string|null  $connection  Of the table, for the database drivers; null for the default one.
     */
    public function __construct(
        public ?FailedJobDriverEnum $driver,
        public ?string $connection,
        public string $table,
    ) {}

    /**
     * @param  array<array-key, mixed>  $failed  As queue.failed holds it.
     */
    public static function fromConfig(array $failed): self
    {
        $connection = $failed['database'] ?? null;
        $table = $failed['table'] ?? null;

        return new self(self::driver($failed), is_string($connection) ? $connection : null, is_string($table) ? $table : '');
    }

    /**
     * As Laravel picks it: any driver it does not know is the database one, once there is a table.
     *
     * @param  array<array-key, mixed>  $failed
     */
    private static function driver(array $failed): ?FailedJobDriverEnum
    {
        return match ($failed['driver'] ?? (array_key_exists('driver', $failed) ? 'null' : 'database')) {
            'null', 'dynamodb' => null,
            'file' => FailedJobDriverEnum::File,
            'database-uuids' => FailedJobDriverEnum::DatabaseUuids,
            default => isset($failed['table']) ? FailedJobDriverEnum::Database : null,
        };
    }
}
