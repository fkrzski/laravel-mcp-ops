<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;

/**
 * Writes a record with a query, as a channel of a database log does, and keeps the records it wrote.
 */
final class QueryingLogHandler extends AbstractProcessingHandler
{
    /** @var list<LogRecord> */
    public static array $records = [];

    protected function write(LogRecord $record): void
    {
        self::$records[] = $record;

        DB::connection()->logQuery('insert into `logs` (`message`) values (?)', [$record->message], 5_000.0);
    }
}
