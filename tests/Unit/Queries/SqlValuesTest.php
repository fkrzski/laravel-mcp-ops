<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Support\Queries\SqlValues;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\QuotingPdo;

mutates(SqlValues::class);

function shopConnection(string $driver): Connection
{
    config(['database.connections.shop' => ['driver' => $driver, 'database' => 'shop']]);
    DB::purge('shop');

    return DB::connection('shop');
}

function hideValues(string $driver, string $sql): ?string
{
    return SqlValues::hide(new QueryExecuted($sql, [], 1_500.0, shopConnection($driver)));
}

it('hides comments, so that a quote in one opens no string', function (string $driver, string $sql, string $hidden): void {
    expect(hideValues($driver, $sql))->toBe($hidden);
})->with([
    'a block on MySQL' => ['mysql', "select 1 /* don't * / jane */ from t where a = 'jane'", 'select ? /*?*/ from t where a = ?'],
    'a block on MariaDB that nests no other' => ['mariadb', "select a /* x /* y */ from t where a = 'jane'", 'select a /*?*/ from t where a = ?'],
    'a line on MySQL' => ['mysql', "select a -- don't\nfrom t # jane's\nwhere a = 'jane' --", "select a /*?*/\nfrom t /*?*/\nwhere a = ? /*?*/"],
    'no line on MySQL without a space' => ['mysql', "select 5--3, 'jane' from t", 'select ?--?, ? from t'],
    'a comment MySQL runs' => ['mysql', "select /*!40001 SQL_NO_CACHE */ a from t where a = /*! 'jane' */ /*M!100100 'jane' */", 'select /*!? SQL_NO_CACHE */ a from t where a = /*! ? */ /*M!? ? */'],
    'a block that never closes on MySQL' => ['mysql', 'select a from t /* jane', 'select a from t /*?*/'],
    'nested blocks' => ['pgsql', "select a /* x /* don't */ jane * / */ from t where a = 'jane'", 'select a /*?*/ from t where a = ?'],
    'a nested block that never closes' => ['sqlite', "select a /* x /* y */ from t where a = 'jane'", 'select a /*?*/'],
    'a line' => ['pgsql', "select a --don't\nfrom t where a #> 'jane'", "select a /*?*/\nfrom t where a #> ?"],
    'no comment in a name or a string' => ['pgsql', "select \"a--b\", \"/*\" from t where a = '--' and b = '/*' and c = 'jane'", 'select "a--b", "/*" from t where a = ? and b = ? and c = ?'],
]);

it('keeps an optimizer hint, unless it holds a quote', function (string $driver): void {
    expect(hideValues($driver, "select /*+ MAX_EXECUTION_TIME(1000) */ a from t where a = 'jane'"))->toBe('select /*+ MAX_EXECUTION_TIME(?) */ a from t where a = ?')
        ->and(hideValues($driver, "select /*+ don't */ a from t where a = 'jane'"))->toBe('select /*?*/ a from t where a = ?');
})->with(['mysql', 'pgsql']);

it('hides the strings of PostgreSQL in dollars', function (string $sql, string $hidden): void {
    expect(hideValues('pgsql', $sql))->toBe($hidden);
})->with([
    'without a tag' => ["select a from t where a = \$\$it's\njane\$\$ and b = 1", 'select a from t where a = ? and b = ?'],
    'with a tag' => ['select a from t where a = $x$jane $$ $y$ $X$ jane$x$ and b = 1', 'select a from t where a = ? and b = ?'],
    'never closed' => ['select a from t where a = $$jane', 'select a from t where a = ?'],
    'but not in a name' => ["select a\$\$b from t where a = 'jane\$\$'", 'select a$$b from t where a = ?'],
]);

it('takes brackets for a name on SQLite and SQL Server alone', function (): void {
    $sql = "select [it's], [a]]b 1] from t where a = 'jane'";

    expect(hideValues('sqlite', $sql))->toBe("select [it's], [a]]b 1] from t where a = ?")
        ->and(hideValues('sqlsrv', $sql))->toBe("select [it's], [a]]b 1] from t where a = ?")
        ->and(hideValues('pgsql', "select a from t where a = any(array['jane', 'x'])"))->toBe('select a from t where a = any(array[?, ?])');
});

it('takes a backslash for an escape when the session does', function (string $driver, string|false $quoted, bool $escapes): void {
    shopConnection($driver)->setPdo(new QuotingPdo($quoted));

    // Read the other way, each of the two would let "jane" through.
    $sql = $escapes ? "select a from t where a = 'it\\' jane' and b = 1" : "select a from t where a = 'C:\\' and b = 'jane'";

    expect(SqlValues::hide(new QueryExecuted($sql, [], 1_500.0, DB::connection('shop'))))->toBe('select a from t where a = ? and b = ?');
})->with([
    'MySQL' => ['mysql', "'\\\\'", true],
    'MySQL under NO_BACKSLASH_ESCAPES' => ['mysql', "'\\'", false],
    'PostgreSQL' => ['pgsql', "'\\'", false],
    'PostgreSQL without standard_conforming_strings' => ['pgsql', "'\\\\'", true],
    'a driver of MySQL that cannot quote' => ['mysql', false, true],
    'another driver that cannot quote' => ['sqlsrv', false, false],
]);

it('reads the string in double quotes of MySQL by the session too', function (): void {
    shopConnection('mysql')->setPdo(new QuotingPdo("'\\'"));

    expect(SqlValues::hide(new QueryExecuted('select a from t where a = "C:\\" and b = "jane"', [], 1_500.0, DB::connection('shop'))))->toBe('select a from t where a = ? and b = ?');
});

it('asks the session the query ran on', function (): void {
    $connection = shopConnection('mysql');

    foreach (['read', 'write', 'direct'] as $type) {
        $connection->setPdo(new QuotingPdo($type === 'write' ? "'\\'" : "'\\\\'"));
        $connection->setReadPdo(new QuotingPdo($type === 'read' ? "'\\'" : "'\\\\'"));
        $connection->setDirectPdo(new QuotingPdo($type === 'direct' ? "'\\'" : "'\\\\'"));

        expect(SqlValues::hide(new QueryExecuted("select a from t where a = 'C:\\' and b = 'jane'", [], 1_500.0, $connection, $type)))->toBe('select a from t where a = ? and b = ?');
    }
});

it('opens no connection only to ask it', function (): void {
    $connection = shopConnection('mysql');
    $connection->setPdo(static fn (): never => throw new RuntimeException('Connected'));

    expect(SqlValues::hide(new QueryExecuted("select a from t where a = 'it\\' jane'", [], 1_500.0, $connection)))->toBe('select a from t where a = ?');
});

it('asks nothing for a query without a backslash', function (): void {
    $connection = shopConnection('mysql');
    $pdo = new QuotingPdo("'\\\\'");
    $connection->setPdo($pdo);

    expect(SqlValues::hide(new QueryExecuted("select a from t where a = 'jane'", [], 1_500.0, $connection)))->toBe('select a from t where a = ?')
        ->and($pdo->asked)->toBe(0);
});
