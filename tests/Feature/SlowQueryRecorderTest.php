<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\McpOpsServiceProvider;
use Fkrzski\LaravelMcpOps\Recorders\QueryOrigins;
use Fkrzski\LaravelMcpOps\Recorders\SlowQueryRecorder;
use Fkrzski\LaravelMcpOps\Support\Locations;
use Fkrzski\LaravelMcpOps\Support\Logs\RecordLogger;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Monolog\LogRecord;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Fixtures\QueryingLogHandler;
use Tests\Fixtures\SlowQueryCommand;
use Tests\Fixtures\SlowQueryJob;

mutates(SlowQueryRecorder::class, QueryOrigins::class, RecordLogger::class);

beforeEach(function (): void {
    $this->logDirectory = logDirectory();
    app()->useStoragePath($this->logDirectory);
    // The tests lie outside the application Testbench builds, so their places are made relative to the package.
    app()->instance(Locations::class, new Locations(dirname(__DIR__, 2)));
    config(['logging.default' => 'null']);
    QueryingLogHandler::$records = [];
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

/**
 * @param  array<string, mixed>  $config
 */
function recordSlowQueries(array $config = []): void
{
    config(['mcp-ops.slow_queries' => ['record' => true, 'threshold_ms' => 1000, 'channel' => null, ...$config]]);

    new McpOpsServiceProvider(app())->boot();
}

function slowQuery(float $ms = 1_500.0, string $sql = 'select * from `orders` where `id` = ?', ?string $connection = null): void
{
    DB::connection($connection)->logQuery($sql, [42], $ms);
}

function ownSlowQueryLog(): string
{
    return storage_path('logs/slow-queries-'.date('Y-m-d').'.log');
}

/**
 * The context of each Slow query record of a log file, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function slowQueryRecords(string $file): array
{
    if (! File::exists($file)) {
        return [];
    }

    $records = [];

    foreach (explode("\n", File::get($file)) as $line) {
        if (preg_match('~^\[[^\]]++\] testing\.WARNING: Slow query (\{.*\}) $~', $line, $matches) === 1) {
            /** @var array<string, mixed> $context */
            $context = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
            $records[] = $context;
        }
    }

    return $records;
}

/**
 * @return list<mixed>
 */
function slowQueryOrigins(): array
{
    return array_column(slowQueryRecords(ownSlowQueryLog()), 'origin');
}

/**
 * A job as a queue hands it to a worker.
 */
function queuedJob(SlowQueryJob $job = new SlowQueryJob): SyncJob
{
    $payload = json_encode([
        'uuid' => (string) Str::uuid(),
        'displayName' => SlowQueryJob::class,
        'job' => 'Illuminate\Queue\CallQueuedHandler@call',
        'maxTries' => null,
        'data' => ['commandName' => SlowQueryJob::class, 'command' => serialize($job)],
    ], JSON_THROW_ON_ERROR);

    return new SyncJob(app(), $payload, 'redis', 'default');
}

/**
 * The job as a long-running queue worker runs it, which throws what the job threw.
 */
function processQueuedJob(SlowQueryJob $job): void
{
    /** @var Worker $worker */
    $worker = app('queue.worker');
    $worker->process('redis', queuedJob($job), new WorkerOptions);
}

describe('records', function (): void {
    it('writes a query slower than the threshold to a file of its own as one warning', function (): void {
        recordSlowQueries();

        $line = __LINE__ + 1;
        DB::connection()->logQuery('select * from `orders` where `user_id` = ? and `status` = ?', [42, 'paid'], 1_840.214);

        $log = File::get(ownSlowQueryLog());

        expect($log)->toMatch('~^\[\d{4}-\d\d\-\d\d \d\d:\d\d:\d\d\] ~')
            ->and(Str::after($log, '] '))->toBe('testing.WARNING: Slow query {"ms":1840.21,"connection":"testing","sql":"select * from `orders` where `user_id` = ? and `status` = ?","location":"tests/Feature/SlowQueryRecorderTest.php:'.$line.'","origin":null} '."\n");
    });

    it('records a slow query of any connection', function (): void {
        config(['database.connections.reports' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        recordSlowQueries();

        slowQuery();
        slowQuery(connection: 'reports');

        expect(array_column(slowQueryRecords(ownSlowQueryLog()), 'connection'))->toBe(['testing', 'reports']);
    });

    it('writes nothing for a query at or under the threshold', function (): void {
        recordSlowQueries(['threshold_ms' => 250]);

        slowQuery(249.99);
        slowQuery(250.0);
        slowQuery(250.01);

        expect(array_column(slowQueryRecords(ownSlowQueryLog()), 'ms'))->toBe([250.01]);
    });

    it('keeps the records of the last 14 days', function (): void {
        File::ensureDirectoryExists(storage_path('logs'));

        foreach (range(1, 20) as $daysAgo) {
            File::put(storage_path('logs/slow-queries-'.date('Y-m-d', strtotime("-{$daysAgo} days")).'.log'), '');
        }

        recordSlowQueries();
        slowQuery();

        $files = array_map(static fn (SplFileInfo $file): string => $file->getFilename(), File::files(storage_path('logs')));

        expect($files)->toHaveCount(14)
            ->toContain(basename(ownSlowQueryLog()), 'slow-queries-'.date('Y-m-d', strtotime('-13 days')).'.log')
            ->not->toContain('slow-queries-'.date('Y-m-d', strtotime('-14 days')).'.log');
    });

    it('leaves every channel of the application out of its own file, the default one too', function (): void {
        config(['logging.default' => 'single', 'logging.channels.single.path' => storage_path('logs/laravel.log')]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message;
        });
        recordSlowQueries();

        slowQuery();

        expect(slowQueryRecords(ownSlowQueryLog()))->toHaveCount(1)
            ->and(File::exists(storage_path('logs/laravel.log')))->toBeFalse()
            ->and($logged)->toBeEmpty();
    });

    it('writes to the channel named alone', function (): void {
        config([
            'logging.default' => 'single',
            'logging.channels.single.path' => storage_path('logs/default.log'),
            'logging.channels.shared' => ['driver' => 'single', 'path' => storage_path('logs/laravel.log')],
        ]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message;
        });
        recordSlowQueries(['channel' => 'shared']);

        slowQuery();

        expect(slowQueryRecords(storage_path('logs/laravel.log')))->toHaveCount(1)
            ->and(File::exists(ownSlowQueryLog()))->toBeFalse()
            ->and(File::exists(storage_path('logs/default.log')))->toBeFalse()
            ->and($logged)->toBeEmpty();
    });

    it('does not record the query its channel runs to write a record', function (): void {
        config(['logging.channels.database' => ['driver' => 'monolog', 'handler' => QueryingLogHandler::class]]);
        recordSlowQueries(['channel' => 'database']);

        slowQuery();
        slowQuery();

        expect(array_map(static fn (LogRecord $record): string => $record->message, QueryingLogHandler::$records))->toBe(['Slow query', 'Slow query']);
    });

    it('reports a record it cannot write and lets the query go on', function (): void {
        Exceptions::fake();
        File::ensureDirectoryExists(storage_path('logs'));
        File::put(storage_path('logs/laravel.log'), '');
        config(['logging.channels.broken' => ['driver' => 'single', 'path' => storage_path('logs/laravel.log/slow-queries.log')]]);
        recordSlowQueries(['channel' => 'broken']);

        slowQuery();

        Exceptions::assertReported(UnexpectedValueException::class);
    });
});

describe('sql', function (): void {
    it('writes the SQL without a value in it', function (string $sql, string $written): void {
        recordSlowQueries();

        slowQuery(sql: $sql);

        expect(slowQueryRecords(ownSlowQueryLog())[0]['sql'] ?? null)->toBe($written);
    })->with([
        'placeholders' => ['select * from `orders` where `user_id` = ? and `status` in (?, ?)', 'select * from `orders` where `user_id` = ? and `status` in (?, ?)'],
        'quoted strings' => ["select * from `orders` where `status` = 'paid' and `note` = 'it''s' and `path` = 'C:\\a' and `name` = ''", 'select * from `orders` where `status` = ? and `note` = ? and `path` = ? and `name` = ?'],
        'an unterminated string' => ["select * from `users` where `email` = 'jane@example.com", 'select * from `users` where `email` = ?'],
        'numbers standing alone' => ['select * from `orders` where `total` > 100 and `rate` = 0.5 and `share` = .5 and `big` = 1e10 and `flag` = 0x1F and `delta` = -3 limit 10 offset 20', 'select * from `orders` where `total` > ? and `rate` = ? and `share` = ? and `big` = ? and `flag` = ? and `delta` = -? limit ? offset ?'],
        'names in backticks' => ["select `2fa`, `it's`, `a``b 1` from `orders` where `orders`.`id` = 7", "select `2fa`, `it's`, `a``b 1` from `orders` where `orders`.`id` = ?"],
        'names in double quotes' => ['select "user 1", "it\'s", "a""b" from "orders" where "orders"."id" = 7', 'select "user 1", "it\'s", "a""b" from "orders" where "orders"."id" = ?'],
        'names with digits' => ['select col1, t2.c3, 2fa_codes.id, café4 from v2_users', 'select col1, t2.c3, 2fa_codes.id, café4 from v2_users'],
    ]);

    it('writes a string in double quotes as a value on MySQL and MariaDB', function (string $driver, string $sql, string $written): void {
        config(['database.connections.shop' => ['driver' => $driver, 'database' => 'shop']]);
        recordSlowQueries();

        slowQuery(sql: $sql, connection: 'shop');

        expect(slowQueryRecords(ownSlowQueryLog())[0]['sql'] ?? null)->toBe($written);
    })->with(['mysql', 'mariadb'])->with([
        'a string' => ['select sleep(0.12) as s from shops where name = "jan@example.com" or id = 1 limit 1', 'select sleep(?) as s from shops where name = ? or id = ? limit ?'],
        'quotes inside strings' => ['select * from `shops` where `a` = "it\'s" and `b` = \'say "hi"\' and `c` = "a""b" and `d` = "a\\"b" and `e` = "C:\\\\" and `f` = ""', 'select * from `shops` where `a` = ? and `b` = ? and `c` = ? and `d` = ? and `e` = ? and `f` = ?'],
        'escaped quotes in a string in single quotes' => ["select * from `shops` where `a` = 'it\\'s' and `b` = 'C:\\\\' and `c` = 'Jane'", 'select * from `shops` where `a` = ? and `b` = ? and `c` = ?'],
        'an escaped line break' => ["select * from `shops` where `a` = \"Jane\\\nDoe\" and `b` = 'Jane\\\nDoe'", 'select * from `shops` where `a` = ? and `b` = ?'],
        'an unterminated string' => ['select * from `shops` where `name` = "Jane Doe', 'select * from `shops` where `name` = ?'],
        'names in backticks' => ['select `2fa`, `a"b`, `a``b 1` from `shops` where `name` = "Jane"', 'select `2fa`, `a"b`, `a``b 1` from `shops` where `name` = ?'],
    ]);

    it('writes what sits in double quotes as a value under ANSI_QUOTES too, which only the server knows for sure', function (): void {
        config(['database.connections.shop' => ['driver' => 'mysql', 'database' => 'shop', 'modes' => ['ANSI_QUOTES']]]);
        recordSlowQueries();

        slowQuery(sql: 'select `id` from "shops" where `name` = \'Jane\'', connection: 'shop');

        expect(slowQueryRecords(ownSlowQueryLog())[0]['sql'] ?? null)->toBe('select `id` from ? where `name` = ?');
    });

    it('keeps names in double quotes and takes a backslash for no escape on any other database', function (string $driver): void {
        config(['database.connections.shop' => ['driver' => $driver, 'database' => 'shop']]);
        recordSlowQueries();

        slowQuery(sql: "select \"user 1\" from \"shops\" where \"path\" = 'C:\\' and \"name\" = 'Jane' and \"note\" = 'a\\\nb' and \"id\" = 1", connection: 'shop');

        expect(slowQueryRecords(ownSlowQueryLog())[0]['sql'] ?? null)->toBe('select "user 1" from "shops" where "path" = ? and "name" = ? and "note" = ? and "id" = ?');
    })->with(['pgsql', 'sqlite', 'sqlsrv']);

    it('takes a backslash for an escape in an E string of PostgreSQL', function (): void {
        config(['database.connections.shop' => ['driver' => 'pgsql', 'database' => 'shop']]);
        recordSlowQueries();

        slowQuery(sql: "select * from \"shops\" where \"a\" = E'it\\'s' and \"b\" = e'C:\\\\' and \"type\"='C:\\' and \"c\" = 'Jane'", connection: 'shop');

        expect(slowQueryRecords(ownSlowQueryLog())[0]['sql'] ?? null)->toBe('select * from "shops" where "a" = ? and "b" = ? and "type"=? and "c" = ?');
    });
});

describe('origin', function (): void {
    it('names a request by its method and the URI of its route, never its path', function (): void {
        recordSlowQueries();
        Route::get('orders/{order}', function (): string {
            slowQuery();

            return 'ok';
        });

        $this->get('/orders/42')->assertOk();

        expect(slowQueryOrigins())->toBe(['GET orders/{order}']);
    });

    it('ends the origin of a request with it, as Octane handles the next one in the same process', function (): void {
        recordSlowQueries();
        Route::get('orders/{order}', function (): string {
            slowQuery();

            return 'ok';
        });
        Route::post('reports', function (): never {
            slowQuery();

            throw new RuntimeException('Report failed');
        });

        $this->get('/orders/42')->assertOk();
        slowQuery();
        $this->post('/reports')->assertServerError();
        slowQuery();

        expect(slowQueryOrigins())->toBe(['GET orders/{order}', null, 'POST reports', null]);
    });

    it('names a job by its name', function (): void {
        recordSlowQueries();

        dispatch_sync(new SlowQueryJob);

        expect(slowQueryOrigins())->toBe([SlowQueryJob::class]);
    });

    it('ends the origin of a job with it, as a queue worker runs the next one in the same process', function (): void {
        recordSlowQueries();

        expect(fn () => processQueuedJob(new SlowQueryJob(fails: true)))->toThrow(RuntimeException::class, 'Sync failed');
        slowQuery();
        processQueuedJob(new SlowQueryJob);
        slowQuery();

        expect(slowQueryOrigins())->toBe([SlowQueryJob::class, null, SlowQueryJob::class, null]);
    });

    it('names a command as artisan and its name', function (): void {
        recordSlowQueries();
        // Laravel fires the events of a command outside of tests only.
        $kernel = app(ConsoleKernel::class);
        $kernel->rerouteSymfonyCommandEvents()->setArtisan(null);
        $kernel->registerCommand(new SlowQueryCommand);

        expect(fn (): int => Artisan::call('reports:slow', ['--fail' => true]))->toThrow(RuntimeException::class, 'Report failed');
        slowQuery();
        Artisan::call('reports:slow');

        expect(slowQueryOrigins())->toBe(['artisan reports:slow', null, 'artisan reports:slow']);
    });

    it('takes up the origin of what ran a job again once the job ends', function (): void {
        recordSlowQueries();
        Route::get('reports', function (): string {
            slowQuery();
            dispatch_sync(new SlowQueryJob);
            slowQuery();

            return 'ok';
        });

        $this->get('/reports')->assertOk();

        expect(slowQueryOrigins())->toBe(['GET reports', SlowQueryJob::class, 'GET reports']);
    });

    it('ends what ran inside a request with it, and nothing else with what never ran', function (): void {
        recordSlowQueries();
        $request = Request::create('/reports');

        event(new RouteMatched(new RoutingRoute('GET', 'reports', []), $request));
        event(new JobProcessing('redis', queuedJob()));
        event(new JobAttempted('redis', queuedJob()));
        slowQuery();
        event(new RequestHandled($request, new Response));
        slowQuery();

        expect(slowQueryOrigins())->toBe([SlowQueryJob::class, null]);
    });
});
