<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Queries;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;

/**
 * Tells the values in the SQL of a query from its names, the way the database that ran it does.
 */
final readonly class SqlValues
{
    private const string BACKTICKS = '`(?:[^`]++|``)*+`';

    private const string DOUBLE_QUOTES = '"(?:[^"]++|"")*+"';

    private const string NUMBER = '(?<![\w.\x80-\xff])(?:0x[\da-f]++|\d++(?:\.\d*+)?(?:e[-+]?\d++)?|\.\d++)(?![\w\x80-\xff])';

    /**
     * The SQL with "?" for every value, or null when it cannot be read.
     */
    public static function hide(QueryExecuted $event): ?string
    {
        return preg_replace(self::pattern($event), '?', $event->sql);
    }

    private static function pattern(QueryExecuted $event): string
    {
        $string = '\'(?:[^\'\\\\]++|\\\\.|\'\')*+(?:\'|\z)';

        // Double quotes hold a string on MySQL, unless ANSI_QUOTES is on, which only the server knows.
        if ($event->connection instanceof MySqlConnection) {
            return '~'.self::BACKTICKS.'(*SKIP)(*FAIL)|'.$string.'|'.strtr($string, "'", '"').'|'.self::NUMBER.'~i';
        }

        return '~(?:'.self::BACKTICKS.'|'.self::DOUBLE_QUOTES.')(*SKIP)(*FAIL)|'.$string.'|'.self::NUMBER.'~i';
    }
}
