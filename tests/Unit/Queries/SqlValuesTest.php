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
