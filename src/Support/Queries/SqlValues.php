<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Str;
use PDO;

/**
 * Tells the values in the SQL of a query from its names, the way the database that ran it does.
 */
final readonly class SqlValues
{
    private const string BACKTICKS = '`(?:[^`]++|``)*+`';

    private const string DOUBLE_QUOTES = '"(?:[^"]++|"")*+"';

    private const string BRACKETS = '\[(?:[^\]]++|\]\])*+\]';

    private const string NUMBER = '(?<![\w.\x80-\xff])(?:0x[\da-f]++|\d++(?:\.\d*+)?(?:e[-+]?\d++)?|\.\d++)(?![\w\x80-\xff])';

    /** An optimizer hint stays, unless it holds a quote. */
    private const string NO_HINT = '(?!/\*\+[^*\'"]*+\*/)';

    /** Comments nest. SQLite's do not, so there one that opens another hides the rest of the query. */
    private const string COMMENT = self::NO_HINT.'(?<comment>/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&comment))*+(?:\*/|\z))|--[^\n]*+';

    /** MySQL runs what a comment opened with "!" holds, and takes "--" for a comment only before a space. */
    private const string MYSQL_COMMENT = self::NO_HINT.'/\*(?!M?!)(?:[^*]++|\*(?!/))*+(?:\*/|\z)|(?:--(?=[\x00-\x20]|\z)|\#)[^\n]*+';

    /** PostgreSQL's $tag$…$tag$, and its E'…', where a backslash is an escape whatever the session says. */
    private const string POSTGRES_STRINGS = '(?<![\w$\x80-\xff])(?:\$(?<tag>(?:[a-z_\x80-\xff][\w\x80-\xff]*+)?+)\$.*?(?:\$(?-i:\k<tag>)\$|\z)|E\'(?:[^\'\\\\]++|\\\\.|\'\')*+(?:\'|\z))';

    /**
     * The SQL with "?" for every value and comment, or null when it cannot be read.
     */
    public static function hide(QueryExecuted $event): ?string
    {
        return preg_replace_callback(
            self::pattern($event),
            static fn (array $match): string => Str::startsWith($match[0], ['/*', '--', '#']) ? '/*?*/' : '?',
            $event->sql,
        );
    }

    private static function pattern(QueryExecuted $event): string
    {
        $backslash = self::backslashEscapes($event) ? '\\\\.' : '\\\\';
        $string = '\'(?:[^\'\\\\]++|'.$backslash.'|\'\')*+(?:\'|\z)';

        // Double quotes hold a string on MySQL, unless ANSI_QUOTES is on, which only the server knows.
        if ($event->connection instanceof MySqlConnection) {
            return '~'.self::BACKTICKS.'(*SKIP)(*FAIL)|'.self::MYSQL_COMMENT.'|'.$string.'|'.strtr($string, "'", '"').'|'.self::NUMBER.'~is';
        }

        $names = self::BACKTICKS.'|'.self::DOUBLE_QUOTES;

        // On PostgreSQL brackets hold the values of an array.
        if ($event->connection instanceof SQLiteConnection || $event->connection instanceof SqlServerConnection) {
            $names .= '|'.self::BRACKETS;
        }

        return '~(?:'.$names.')(*SKIP)(*FAIL)|'.self::COMMENT.'|'.self::POSTGRES_STRINGS.'|'.$string.'|'.self::NUMBER.'~is';
    }

    /**
     * Whether a backslash is an escape in a string, which the session decides on MySQL and PostgreSQL. The driver knows it without a query: it doubles the backslash it quotes only then.
     */
    private static function backslashEscapes(QueryExecuted $event): bool
    {
        $pdo = str_contains($event->sql, '\\') ? self::pdo($event->connection, $event->readWriteType) : null;

        return match ($pdo?->quote('\\')) {
            "'\\'" => false,
            "'\\\\'" => true,
            default => $event->connection instanceof MySqlConnection,
        };
    }

    /**
     * The PDO the query ran on, but never one opened only to ask it.
     */
    private static function pdo(Connection $connection, ?string $type): ?PDO
    {
        $pdo = match ($type) {
            'read' => $connection->getRawReadPdo(),
            'direct' => $connection->getRawDirectPdo(),
            default => $connection->getRawPdo(),
        };

        return $pdo instanceof PDO ? $pdo : null;
    }
}
