<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Queues;

/**
 * The drivers of queue.failed whose jobs the failed-jobs tool reads.
 */
enum FailedJobDriverEnum: string
{
    case Database = 'database';
    case DatabaseUuids = 'database-uuids';
    case File = 'file';
}
