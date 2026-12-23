<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;
use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Illuminate\Database\UniqueConstraintViolationException;

mutates(LogRedactionService::class);

/**
 * @param  array<string, string>  $customMasks
 */
function logRedaction(array $customMasks = [], MaskEnum ...$off): LogRedactionService
{
    return new LogRedactionService(array_values(array_filter(MaskEnum::cases(), static fn (MaskEnum $mask): bool => ! in_array($mask, $off, true))), $customMasks);
}

it('masks secrets and personal data', function (string $text, string $redacted): void {
    expect(logRedaction()->redact($text))->toBe($redacted);
})->with([
    'an API key' => ['GET https://api.example.com/v2/users?key=ABCDEF0123456789&ids=1', 'GET https://api.example.com/v2/users?key=[secret]&ids=1'],
    'a token' => ['GET /callback?token=abc.def', 'GET /callback?token=[secret]'],
    'an access token' => ['GET /me?page=1&access_token=xyz', 'GET /me?page=1&access_token=[secret]'],
    'an Authorization header' => ['{"Authorization":"Bot MTIz.abc"}', '{"Authorization":"Bot [secret]"}'],
    'a bearer header' => ['Authorization: Bearer eyJ0.eyJ1.sig', 'Authorization: Bearer [secret]'],
    'a bearer token on its own' => ['sent with Bearer abc123==', 'sent with Bearer [secret]'],
    'a Discord webhook' => ['POST https://discord.com/api/webhooks/123456/AbC-dEf_9 failed', 'POST https://discord.com/api/webhooks/[secret] failed'],
    'an IPv4 address ending a sentence' => ['Too many attempts from 203.0.113.7.', 'Too many attempts from [ip].'],
    'an IPv6 address' => ['client 2001:db8::1 refused', 'client [ip] refused'],
    'an e-mail address' => ['Mail to jane.doe+news@example.com bounced', 'Mail to [email] bounced'],
    'the user ID Laravel adds to an exception' => ['{"userId":42,"exception":"x"}', '{"userId":"[user]","exception":"x"}'],
    'a user ID in quotes' => ['{"userId": "9f2c","exception":"x"}', '{"userId":"[user]","exception":"x"}'],
]);

it('masks the values a database error carries', function (string $text, string $redacted): void {
    expect(logRedaction()->redact($text))->toBe($redacted);
})->with([
    'bound values, which Laravel writes without quotes' => [
        'UNIQUE constraint failed: users.name (Connection: sqlite, Database: :memory:, SQL: insert into "users" ("name", "age") values (Jane Doe, 42))',
        'UNIQUE constraint failed: users.name (Connection: sqlite, Database: :memory:, SQL: insert into "users" ("name", "age") values (?, ?))',
    ],
    'a bound value with a quote in it' => [
        "no such column: nope (Connection: sqlite, SQL: update \"users\" set \"nope\" = 1 where \"name\" = O'Brien and \"age\" = 7)",
        'no such column: nope (Connection: sqlite, SQL: update "users" set "nope" = ? where "name" = ? and "age" = ?)',
    ],
    'numbers, but not the digits of a name' => [
        'SQL: select * from `epc30` where `table2`.`id` = 15 limit 1',
        'SQL: select * from `epc30` where `table2`.`id` = ? limit ?',
    ],
    'quoted literals' => [
        "SQL: select * from `users` where `name` = 'O\\'Brien' or `name` = 'it''s'",
        "SQL: select * from `users` where `name` = '?' or `name` = '?'",
    ],
    'a literal that never closes' => [
        'SQL: select * from "users" where "name" = \'Jane and "age" = 7',
        'SQL: select * from "users" where "name" = \'?\'',
    ],
    'functions, casts and placeholders' => [
        'SQL: select count(*) as aggregate from "users" where lower("email") = jane and "created_at"::date = 2026-11-05 and ("tags")::jsonb @> ?::jsonb and "id" in (?, ?)',
        'SQL: select count(*) as aggregate from "users" where lower("email") = ? and "created_at"::date = ? and ("tags")::jsonb @> ?::jsonb and "id" in (?, ?)',
    ],
    'a JSON value' => [
        'SQL: insert into "profiles" ("meta") values ({"phone":"600100200"})',
        'SQL: insert into "profiles" ("meta") values (?)',
    ],
    'a value another mask replaced' => [
        'SQL: select * from "users" where "email" = jane@example.com',
        'SQL: select * from "users" where "email" = [email]',
    ],
    'the query before the context of the record' => [
        'no such column: nope (Connection: sqlite, SQL: select * from "users" where "id" = 42) {"userId":"[user]","exception":"[object] (QueryException(code: 0): no such column: nope (Connection: sqlite, SQL: select * from \"users\" where \"id\" = 42) at /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:838)',
        'no such column: nope (Connection: sqlite, SQL: select * from "users" where "id" = ?) {"userId":"[user]","exception":"[object] (QueryException(code: 0): no such column: nope (Connection: sqlite, SQL: select * from \"users\" where \"id\" = ?) at /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:838)',
    ],
    'the query of an exception thrown on Windows' => [
        'SQL: select * from \"users\" where \"id\" = 42) at C:\\\\app\\\\vendor\\\\laravel\\\\framework\\\\src\\\\Illuminate\\\\Database\\\\Connection.php:838)',
        'SQL: select * from \"users\" where \"id\" = ?) at C:\\\\app\\\\vendor\\\\laravel\\\\framework\\\\src\\\\Illuminate\\\\Database\\\\Connection.php:838)',
    ],
    "the query in PHP's own form of the exception" => [
        "no such column: nope (Connection: sqlite, SQL: select * from \"users\" where \"id\" = 42) in /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:838\nStack trace:\n#0 /app/app/Jobs/SyncUsers.php(21): Illuminate\\Database\\Connection->select()",
        "no such column: nope (Connection: sqlite, SQL: select * from \"users\" where \"id\" = ?) in /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:838\nStack trace:\n#0 /app/app/Jobs/SyncUsers.php(21): Illuminate\\Database\\Connection->select()",
    ],
    'a query over several lines' => [
        "SQL: select *\nfrom \"users\"\nwhere \"id\" in (select \"user_id\" from \"posts\")\nand \"name\" = Jane) {\"userId\":\"[user]\"}",
        "SQL: select *\nfrom \"users\"\nwhere \"id\" in (select \"user_id\" from \"posts\")\nand \"name\" = ?) {\"userId\":\"[user]\"}",
    ],
    "MySQL's duplicate entry" => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane' for key 'users.users_name_unique' (Connection: mysql, SQL: insert into `users` (`name`) values (jane))",
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '?' for key '?' (Connection: mysql, SQL: insert into `users` (`name`) values (?))",
    ],
    "MySQL's incorrect value" => [
        "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: 'abc' for column 'age' at row 1",
        "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: '?' for column '?' at row 1",
    ],
    'the cause of a query exception' => [
        "[previous exception] [object] (PDOException(code: 23000): SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane' for key 'users.users_name_unique' at /app/vendor/laravel/framework/src/Illuminate/Database/MySqlConnection.php:53)",
        "[previous exception] [object] (PDOException(code: 23000): SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '?' for key '?' at /app/vendor/laravel/framework/src/Illuminate/Database/MySqlConnection.php:53)",
    ],
    'a value of the driver with a quote in it' => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'O'Brien' for key 'users.users_name_unique'",
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '?' for key '?'",
    ],
    'a quote of the driver that never closes' => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane' for key 'users.users_name_unique' at /home/o'brien/app/Connection.php:53)",
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '?' for key '?' at /home/o'brien/app/Connection.php:53)",
    ],
    "PostgreSQL's duplicate key" => [
        'DETAIL:  Key (email)=(jane) already exists. (Connection: pgsql, SQL: insert into "users" ("email") values (jane))',
        'DETAIL:  Key (email)=(?) already exists. (Connection: pgsql, SQL: insert into "users" ("email") values (?))',
    ],
    'a key of an expression' => ['DETAIL:  Key (lower(email::text))=(jane) already exists.', 'DETAIL:  Key (lower(email::text))=(?) already exists.'],
    'a missing foreign key' => ['DETAIL:  Key (user_id)=(42) is not present in table "users".', 'DETAIL:  Key (user_id)=(?) is not present in table "users".'],
    'a key still referenced' => ['DETAIL:  Key (id)=(42) is still referenced from table "posts".', 'DETAIL:  Key (id)=(?) is still referenced from table "posts".'],
    'conflicting keys' => [
        'DETAIL:  Key (room, during)=(1, [2026-11-05,2026-11-06)) conflicts with existing key (room, during)=(1, [2026-11-05,2026-11-07)).',
        'DETAIL:  Key (room, during)=(?) conflicts with existing key (room, during)=(?).',
    ],
    'a key of an ending nobody listed' => ['DETAIL:  Key (email)=(jane) clashes', 'DETAIL:  Key (email)=(?'],
    "PostgreSQL's failing row" => [
        'DETAIL:  Failing row contains (1, null, Jane Doe (admin), 2026-11-05 12:00:01). (Connection: pgsql, SQL: insert into "users" ("name") values (null))',
        'DETAIL:  Failing row contains (?). (Connection: pgsql, SQL: insert into "users" ("name") values (null))',
    ],
    'a failing row without its ending' => ['DETAIL:  Failing row contains (1, jane', 'DETAIL:  Failing row contains (?'],
    "PostgreSQL's invalid input" => [
        'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: "jane" (Connection: pgsql, SQL: select * from "users" where "id" = jane limit 1)',
        'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: "?" (Connection: pgsql, SQL: select * from "users" where "id" = ? limit ?)',
    ],
    'invalid input in the context of the record' => [
        'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: \"jane\" at /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:571)',
        'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: \"?\" at /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:571)',
    ],
    'a number out of range' => [
        'SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  value "600100200300" is out of range for type integer',
        'SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  value "?" is out of range for type integer',
    ],
    "SQL Server's duplicate key" => [
        "SQLSTATE[23000]: [Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Violation of UNIQUE KEY constraint 'users_email_unique'. Cannot insert duplicate key in object 'dbo.users'. The duplicate key value is (jane).",
        "SQLSTATE[23000]: [Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Violation of UNIQUE KEY constraint '?'. Cannot insert duplicate key in object '?'. The duplicate key value is (?).",
    ],
]);

it('masks a string in double quotes in a query of MySQL or MariaDB', function (string $connection, string $sql, string $masked): void {
    $redaction = new LogRedactionService([MaskEnum::SqlValues], [], ['shop' => 'mysql', 'reports' => 'mariadb', 'tidb' => 'tidb']);

    expect($redaction->redact("no such column (Connection: {$connection}, SQL: {$sql})"))->toBe("no such column (Connection: {$connection}, SQL: {$masked})");
})->with([
    'a word, by the driver of the connection' => ['shop', 'select * from shops where name = "Jane"', 'select * from ? where ? = ?'],
    'on MariaDB' => ['reports', 'select * from `shops` where `name` = "Jane"', 'select * from `shops` where `name` = ?'],
    'on a read connection, with its host' => ['shop::read, Host: 10.0.0.1, 10.0.0.2, Port: 3306, Database: shop', 'select * from `shops` where `name` = "Jane"', 'select * from `shops` where `name` = ?'],
    'on a connection the config does not hold, by its backticks' => ['tenant', 'select * from `shops` where `name` = "Jane"', 'select * from `shops` where `name` = ?'],
    'on a driver of its own, by its backticks' => ['tidb', 'select * from `shops` where `name` = "Jane"', 'select * from `shops` where `name` = ?'],
    'a string that reads as SQL' => ['shop', 'select * from `shops` where `name` in ("Jane and Doe(x)", "a, b") and `id` = 1', 'select * from `shops` where `name` in (?, ?) and `id` = ?'],
    'a string next to its operator' => ['shop', 'select * from `shops` where name="Jane and Doe(x)" and `id` = 1', 'select * from `shops` where ? and `id` = ?'],
    'quotes in a string' => ['shop', 'select * from `shops` where `a` = "a""b" and `b` = "a\\"b" and `c` = "" and `d` = \'say "hi"\'', "select * from `shops` where `a` = ? and `b` = ? and `c` = ? and `d` = '?'"],
    'a string that never closes' => ['shop', 'select * from `shops` where `name` = "Jane and Doe', 'select * from `shops` where `name` = ?'],
    'quotes in a binding' => ['shop', 'update `shops` set `meta` = {"name": "Jane, Doe"}, `size` = 5" where `id` = 1', 'update `shops` set `meta` = ?, `size` = ? where `id` = ?'],
    'as the context of a record escapes them' => ['shop', 'select * from `shops` where `name` = \"Jane and Doe\" and `id` = 1', 'select * from `shops` where `name` = ? and `id` = ?'],
]);

it('keeps the names in double quotes in a query of another database', function (string $connection, string $sql, string $masked): void {
    $redaction = new LogRedactionService([MaskEnum::SqlValues], [], ['shop' => 'pgsql', 'local' => 'sqlite', 'erp' => 'sqlsrv']);

    expect($redaction->redact("no such column (Connection: {$connection}, SQL: {$sql})"))->toBe("no such column (Connection: {$connection}, SQL: {$masked})");
})->with([
    'PostgreSQL, whatever backticks a binding holds' => ['shop', 'select "id" from "shops" where "name" = `Jane`s', 'select "id" from "shops" where "name" = ?'],
    'SQLite' => ['local', 'select "id" from `shops` where "name" = Jane', 'select "id" from `shops` where "name" = ?'],
    'SQL Server' => ['erp', 'select "id" from [shops] where "name" = `Jane`s', 'select "id" from [shops] where "name" = ?'],
    'a connection the config does not hold' => ['tenant', 'select "id" from "shops" where "name" = Jane', 'select "id" from "shops" where "name" = ?'],
]);

it('masks the whole of a value that reads as SQL or as the end of itself', function (string $text, string $masked): void {
    $redaction = new LogRedactionService([MaskEnum::SqlValues], [], ['shop' => 'mysql', 'erp' => 'pgsql']);

    expect($redaction->redact($text))->toBe($masked);
})->with([
    'a binding that ends as a function' => ['(Connection: shop, SQL: insert into `t` (`a`) values (Doe Jane(admin)))', '(Connection: shop, SQL: insert into `t` (`a`) values (?(?)))'],
    'a string next to its operator' => ["(Connection: erp, SQL: select \"a\" from \"t\" where a='Doe Jane(x)' and b = E'Doe Jane(x)' and \"c\" = 1)", '(Connection: erp, SQL: select "a" from "t" where ? and ? = ? and "c" = ?)'],
    'a string that ends in a backslash' => ["(Connection: erp, SQL: select \"a\" from \"t\" where \"b\" = 'C:\\' and \"c\" = 'say \"jane\" x')", "(Connection: erp, SQL: select \"a\" from \"t\" where \"b\" = '?' and \"c\" = '?')"],
    'a list in JSON' => ['(Connection: erp, SQL: insert into "t" ("a", "b") values (["x","jane","y"], 1))', '(Connection: erp, SQL: insert into "t" ("a", "b") values (?, ?))'],
    'an object in JSON' => ['(Connection: erp, SQL: insert into "t" ("a", "b") values ({"a": [1, "jane)", {"b": "x\"]"}], "c": "jane", "d": 1}, 1))', '(Connection: erp, SQL: insert into "t" ("a", "b") values (?, ?))'],
    'JSON as the context of a record escapes it' => ['SQL: insert into \"t\" (\"a\", \"b\") values ([\"x\\\\\\\\\",\"jane\",\"it\\\\\\"s\",\n true], 1)', 'SQL: insert into \"t\" (\"a\", \"b\") values (?, ?)'],
    'JSON that never closes' => ['(Connection: erp, SQL: insert into "t" ("a", "b") values ([true, "jane", "x, 1))', '(Connection: erp, SQL: insert into "t" ("a", "b") values (?)'],
    'words in double quotes' => ['(Connection: erp, SQL: insert into "t" ("a", "b", "c") values (Jane "Doe" Smith, "Doe" Jane, Jane "Doe"))', '(Connection: erp, SQL: insert into "t" ("a", "b", "c") values (?, ?, ?))'],
    "MySQL's duplicate entry" => ["SQLSTATE[23000]: 1062 Duplicate entry 'Doe 'n' Jane\n' for key 'jane' Doe' for key 't.a' (Connection: shop, SQL: x)", "SQLSTATE[23000]: 1062 Duplicate entry '?' for key '?' (Connection: shop, SQL: ?)"],
    "MySQL's incorrect value" => ["SQLSTATE[HY000]: 1366 Incorrect integer value: 'Doe 'n'\nJane' for column 'age' at row 1 at /app/Connection.php:571)", "SQLSTATE[HY000]: 1366 Incorrect integer value: '?' for column '?' at row 1 at /app/Connection.php:571)"],
    "MySQL's syntax error" => ["SQLSTATE[42000]: 1064 the right syntax to use near ''Doe\n Jane' x' at line 2 (Connection: shop, SQL: x)", "SQLSTATE[42000]: 1064 the right syntax to use near '?' at line 2 (Connection: shop, SQL: ?)"],
    "PostgreSQL's invalid input" => ["SQLSTATE[22P02]: 7 ERROR:  invalid input syntax for type integer: \"Doe \"x\" y\nJane\"\nCONTEXT:  unnamed portal parameter \$1 = 'Doe\nJane' (Connection: erp, SQL: x)", "SQLSTATE[22P02]: 7 ERROR:  invalid input syntax for type integer: \"?\"\nCONTEXT:  unnamed portal parameter ? (Connection: erp, SQL: ?)"],
    "PostgreSQL's invalid input as the context of a record escapes it" => ['SQLSTATE[22P02]: 7 ERROR:  invalid input syntax for type integer: \"jane\"\nLINE 1: select \'jane\'\n               ^ (Connection: erp, SQL: x)', 'SQLSTATE[22P02]: 7 ERROR:  invalid input syntax for type integer: \"?\"\nLINE 1: ?\n               ^ (Connection: erp, SQL: ?)'],
    "PostgreSQL's invalid JSON" => ["DETAIL:  Token \"jane\". x\" is invalid.\nCONTEXT:  JSON data, line 1: {\"a\": jane... (Connection: erp, SQL: x)", "DETAIL:  Token \"?\" is invalid.\nCONTEXT:  JSON data, line 1: ? (Connection: erp, SQL: ?)"],
    'what PostgreSQL expected in it' => ['DETAIL:  Expected string or "}", but found "jane".', 'DETAIL:  Expected string or "}", but found "?".'],
    'the line PostgreSQL repeats' => ["ERROR:  column \"nope\" does not exist\nLINE 1: ...ne' and nope = 'Doe(x)...\n                   ^\nHINT:  Perhaps you meant \"t.name\".", "ERROR:  column \"nope\" does not exist\nLINE 1: ?\n                   ^\nHINT:  Perhaps you meant \"t.name\"."],
    'where PostgreSQL stopped reading' => ["ERROR:  unterminated quoted string at or near \"'Doe \"x\"\nJane\"\nLINE 1: x", "ERROR:  unterminated quoted string at or near \"'?'\"\nLINE 1: ?"],
    'the keyword PostgreSQL stopped at' => ["ERROR:  syntax error at or near \"from\"\nLINE 1: x", "ERROR:  syntax error at or near \"from\"\nLINE 1: ?"],
    'the name PostgreSQL stopped at' => ["ERROR:  syntax error at or near \"\"shops\"\"\nLINE 1: x", "ERROR:  syntax error at or near \"\"shops\"\"\nLINE 1: ?"],
    'where SQLite stopped reading' => ['SQLSTATE[HY000]: General error: 1 near "jane": syntax error (Connection: x, SQL: x)', 'SQLSTATE[HY000]: General error: 1 near "?": syntax error (Connection: x, SQL: ?)'],
    "PostgreSQL's duplicate key" => ["DETAIL:  Key (a)=(Doe). (x)\nJane) already exists.", 'DETAIL:  Key (a)=(?) already exists.'],
    "PostgreSQL's failing row" => ["DETAIL:  Failing row contains (1, Doe). x\nJane). (Connection: erp, SQL: x)", 'DETAIL:  Failing row contains (?). (Connection: erp, SQL: ?)'],
]);

it('masks a query exception as Laravel logs it, but keeps where it was thrown', function (string $message, string $cause, string $masked): void {
    $record = exceptionLogRecord('2026-11-05 10:00:00', UniqueConstraintViolationException::class, $message, '/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:838', [
        '/app/app/Http/Controllers/SignupController.php(21): Illuminate\\Database\\Connection->insert()',
    ], causes: exceptionLogCause('PDOException', $cause, '/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:571'));

    expect(logRedaction()->redact($record))
        ->toContain("production.ERROR: {$masked} {\"userId\":\"[user]\"", '(Illuminate\\\\Database\\\\UniqueConstraintViolationException(code: 0): ', 'Connection.php:838)', 'SignupController.php(21)', '(PDOException(code: 0): ', 'Connection.php:571)')
        ->not->toContain('jane', '42');
})->with([
    'MySQL' => [
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane' for key 'users.users_name_unique' (Connection: mysql, SQL: insert into `users` (`name`, `age`) values (jane, 42))",
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane' for key 'users.users_name_unique'",
        "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '?' for key '?' (Connection: mysql, SQL: insert into `users` (`name`, `age`) values (?, ?))",
    ],
    'PostgreSQL' => [
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_name_unique\"\nDETAIL:  Key (name)=(jane) already exists. (Connection: pgsql, SQL: insert into \"users\" (\"name\", \"age\") values (jane, 42))",
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_name_unique\"\nDETAIL:  Key (name)=(jane) already exists.",
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_name_unique\"\nDETAIL:  Key (name)=(?) already exists. (Connection: pgsql, SQL: insert into \"users\" (\"name\", \"age\") values (?, ?))",
    ],
]);

it('leaves text without secrets or personal data alone', function (string $text): void {
    expect(logRedaction()->redact($text))->toBe($text);
})->with([
    'times' => '[2026-11-05 12:00:01] production.ERROR: retried at 12:00:01',
    'static calls that read as hex' => 'DB::table() Facade::__callStatic() Bad::method() Add::x()',
    'quotes outside a database error' => "Undefined array key 'name'",
    'query parameters named like a secret' => '/posts?page=2&keyword=foo&monkey=1',
    'the names in a database error' => 'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "users_email_unique"',
]);

it('leaves the data of a mask turned off alone', function (MaskEnum $mask, string $text): void {
    expect(logRedaction([], $mask)->redact($text))->toBe($text);
})->with([
    'secrets' => [MaskEnum::Secrets, 'GET /callback?token=abc.def'],
    'e-mail addresses' => [MaskEnum::Emails, 'Mail to jane@example.com bounced'],
    'user IDs' => [MaskEnum::UserIds, '{"userId":42}'],
    'IPv4 addresses' => [MaskEnum::IpAddresses, 'Too many attempts from 203.0.113.7'],
    'IPv6 addresses' => [MaskEnum::IpAddresses, 'client 2001:db8::1 refused'],
    'SQL values' => [MaskEnum::SqlValues, "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane' for key 'users.users_name_unique' (Connection: mysql, SQL: insert into `users` (`name`, `age`) values (jane, 42))"],
    'values of PostgreSQL' => [MaskEnum::SqlValues, 'DETAIL:  Key (email)=(jane) already exists. Failing row contains (1, jane).'],
]);

it('masks the patterns of the application before the built-in ones', function (): void {
    $redaction = logRedaction(['~(order )\d+~' => '$1[order]', '~jane@example\.com~' => '[customer]']);

    expect($redaction->redact('order 1234 for jane@example.com, mailed john@example.com'))->toBe('order [order] for [customer], mailed [email]');
});

it('returns nothing of a text a mask fails on rather than the text unmasked', function (): void {
    expect(logRedaction(['~order-\d+~u' => '[order]'])->redact("Refund of order-42 to jane@example.com \xff"))->toBeEmpty();
});

it('masks the quoted arguments of a call in a stack frame', function (string $frame, string $redacted): void {
    expect(logRedaction()->redactFrame($frame))->toBe($redacted);
})->with([
    'after the location' => ["#3 /app/app/Http/Controllers/FooController.php(15): App\\Foo->call('Some Nick', 2, 'x')", "#3 /app/app/Http/Controllers/FooController.php(15): App\\Foo->call('…', 2, '…')"],
    'of an internal function' => ["#4 [internal function]: App\\Foo->call('Some Nick')", "#4 [internal function]: App\\Foo->call('…')"],
    'not quotes in the location' => ["#5 /app/it's/Foo.php(15): App\\Foo->call()", "#5 /app/it's/Foo.php(15): App\\Foo->call()"],
]);

it('leaves the arguments of a call alone with the mask turned off', function (): void {
    $frame = "#3 /app/app/Foo.php(15): App\\Foo->call('Some Nick')";

    expect(logRedaction([], MaskEnum::CallArguments)->redactFrame($frame))->toBe($frame);
});

it('names the masks it applies and counts the ones of the application', function (): void {
    expect(logRedaction(['~a~' => 'b', '~c~' => 'd'], MaskEnum::Emails, MaskEnum::SqlValues)->maskMeta())
        ->toBe(['masks' => ['secrets', 'ip_addresses', 'user_ids', 'call_arguments'], 'customMasks' => 2]);
});

it('tells whether a mask applies', function (): void {
    $redaction = logRedaction([], MaskEnum::Emails);

    expect($redaction->applies(MaskEnum::Secrets))->toBeTrue()
        ->and($redaction->applies(MaskEnum::Emails))->toBeFalse();
});

it('masks the key of a model a job is tagged with', function (string $tag, string $redacted): void {
    expect(logRedaction()->redactTag($tag))->toBe($redacted);
})->with([
    'an integer key' => ['App\\Models\\User:42', 'App\\Models\\User:[key]'],
    'a UUID key' => ['App\\Models\\Order:9b2f0c3e-1d4a-4f6b-8c7d-2e5f6a7b8c9d', 'App\\Models\\Order:[key]'],
    'a key with a colon' => ['Domain\\Billing\\Invoice:2026:17', 'Domain\\Billing\\Invoice:[key]'],
    'a key of other text' => ['App\\Models\\Customer:jane@example.com', 'App\\Models\\Customer:[key]'],
]);

it('masks a tag of the application as any text', function (string $tag, string $redacted): void {
    expect(logRedaction(['~steam:\d+~' => 'steam:[steam-id]'])->redactTag($tag))->toBe($redacted);
})->with([
    'a plain tag' => ['reports', 'reports'],
    'a name and value without a class' => ['queue:mails', 'queue:mails'],
    'a class without a key' => ['App\\Models\\User', 'App\\Models\\User'],
    'personal data' => ['mail:jane@example.com', 'mail:[email]'],
    'a custom mask' => ['steam:76561198000000001', 'steam:[steam-id]'],
]);

it('leaves the key of a model tag alone with the user_ids mask off', function (): void {
    expect(logRedaction([], MaskEnum::UserIds)->redactTag('App\\Models\\User:42'))->toBe('App\\Models\\User:42');
});
