<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Queries;

use Illuminate\Database\Events\QueryExecuted;

/**
 * Tells the values in the SQL of a query from its names.
 */
final readonly class SqlValues
{
    private const string BACKTICKS = '`(?:[^`]++|``)*+`';

    private const string DOUBLE_QUOTES = '"(?:[^"]++|"")*+"';

    private const string NUMBER = '(?<![\w.\x80-\xff])(?:0x[\da-f]++|\d++(?:\.\d*+)?(?:e[-+]?\d++)?|\.\d++)(?![\w\x80-\xff])';

    private const string VALUE = '~(?:'.self::BACKTICKS.'|'.self::DOUBLE_QUOTES.')(*SKIP)(*FAIL)|\'(?:[^\'\\\\]++|\\\\.|\'\')*+(?:\'|\z)|'.self::NUMBER.'~i';

    /**
     * The SQL with "?" for every value, or null when it cannot be read.
     */
    public static function hide(QueryExecuted $event): ?string
    {
        return preg_replace(self::VALUE, '?', $event->sql);
    }
}
