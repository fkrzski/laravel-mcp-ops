<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\LogEntryDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologExceptionDto;
use Fkrzski\LaravelMcpOps\Dto\Logs\MonologRecordDto;
use Fkrzski\LaravelMcpOps\Services\Logs\MonologRecordService;
use Illuminate\Contracts\Container\BindingResolutionException;
use Monolog\Level;

mutates(MonologRecordService::class);

function writtenMonologRecord(string $written, string $time = '2026-11-05 10:00:00', Level $level = Level::Error): MonologRecordDto
{
    [$day, $clock] = explode(' ', $time);

    return new MonologRecordDto($day, $clock, $level, explode("\n", rtrim($written, "\n")));
}

describe('loggedMessage', function (): void {
    it('leaves out the header and the context and extra data Laravel appends', function (): void {
        $record = writtenMonologRecord('[2026-11-05T00:30:00.000000+01:00] production.ERROR: Payment 123 failed {"order":123} {"request":"abc"} ');

        expect(monologRecordService()->loggedMessage($record))->toBe('Payment 123 failed');
    });
});

describe('recordedContext', function (): void {
    it('reads the context of a record with the message, without the extra data after it', function (): void {
        $record = writtenMonologRecord('[2026-11-05 10:00:00] production.INFO: Scheduled task {"task":"\'artisan\' orders:export","tags":{"a":"{\"}"},"ms":12} {"request":"abc"} ');

        expect(monologRecordService()->recordedContext($record, 'Scheduled task'))->toBe(['task' => "'artisan' orders:export", 'tags' => ['a' => '{"}'], 'ms' => 12]);
    });

    it('reads a line break the formatter wrote as it is', function (): void {
        $record = writtenMonologRecord("[2026-11-05 10:00:00] production.INFO: Scheduled task {\"task\":\"Export\nthe orders\"} ");

        expect(monologRecordService()->recordedContext($record, 'Scheduled task'))->toBe(['task' => "Export\nthe orders"]);
    });

    it('reads none of a record with another message, without a context or with a broken one', function (string $written): void {
        expect(monologRecordService()->recordedContext(writtenMonologRecord('[2026-11-05 10:00:00] production.INFO: '.$written), 'Scheduled task'))->toBeNull();
    })->with([
        'another message' => ['Slow query {"task":"Export the orders"} '],
        'a message that goes on' => ['Scheduled task failed {"task":"Export the orders"} '],
        'no context' => ['Scheduled task '],
        'a context cut short' => ['Scheduled task {"task":"Export'],
        'no JSON' => ['Scheduled task {"task" "Export the orders"} '],
    ]);
});

describe('exception', function (): void {
    it('takes the exception apart into its class, message, places and causes', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', 'Fkrzski\\SteamApiSdk\\Exceptions\\SteamConnectionException', 'GetOwnedGames: Connection timed out', '/app/vendor/fkrzski/php-steam-api-sdk/src/Exceptions/SteamConnectionException.php:19', [
            '/app/vendor/fkrzski/php-steam-api-sdk/src/SteamConnector.php(428): Fkrzski\\SteamApiSdk\\Exceptions\\SteamConnectionException::fromFatalRequest(Object(Saloon\\Exceptions\\Request\\FatalRequestException))',
            '[internal function]: GuzzleHttp\\Promise\\Promise->wait()',
            '/app/app/Services/ReportBuilder.php(462): GuzzleHttp\\Promise\\Promise->wait()',
            "/app/public/frankenphp-worker.php(3): require('...')",
        ], causes: exceptionLogCause('PDOException', 'Column not found', '/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:406', ['/app/app/Services/FooService.php(10): Illuminate\\Database\\Connection->select()'])));

        expect(monologRecordService()->exception($record))->toEqual(new MonologExceptionDto(
            class: 'Fkrzski\\SteamApiSdk\\Exceptions\\SteamConnectionException',
            message: 'GetOwnedGames: Connection timed out',
            thrownAt: '/app/vendor/fkrzski/php-steam-api-sdk/src/Exceptions/SteamConnectionException.php:19',
            frames: ['/app/vendor/fkrzski/php-steam-api-sdk/src/SteamConnector.php:428', '/app/app/Services/ReportBuilder.php:462', '/app/public/frankenphp-worker.php:3'],
            location: 'app/Services/ReportBuilder.php:462',
            causes: [new MonologExceptionDto(
                class: 'PDOException',
                message: 'Column not found',
                thrownAt: '/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:406',
                frames: ['/app/app/Services/FooService.php:10'],
                location: 'app/Services/FooService.php:10',
                causes: [],
            )],
        ));
    });

    it('reads the class and message out of the escaped JSON of the context', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', BindingResolutionException::class, 'Target class [App\\Services\\Foo] "does not" exist.', '/app/app/Foo.php:12'));

        expect(monologRecordService()->exception($record))
            ->class->toBe(BindingResolutionException::class)
            ->message->toBe('Target class [App\\Services\\Foo] "does not" exist.');
    });

    it('keeps the lines of a message of several lines', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', "Sync failed:\n  the API said no", '/app/app/Foo.php:12'));

        expect(monologRecordService()->exception($record)?->message)->toBe("Sync failed:\n  the API said no");
    });

    it('takes the line it was thrown at as the location before its stack frames', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', 'ErrorException', 'Unhandled match case 0', '/app/storage/framework/views/85d761b949c487108ad7ef7602b47288.php:26', ['/app/app/Http/Middleware/FooMiddleware.php(47): Illuminate\\Pipeline\\Pipeline->handle()']));

        expect(monologRecordService()->exception($record)?->location)->toBe('storage/framework/views/85d761b949c487108ad7ef7602b47288.php:26');
    });

    it('has no location for an exception that only passed through vendor and the entry files', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', 'Worker died', '/app/vendor/laravel/framework/src/Illuminate/Queue/Worker.php:812', [
            '/app/vendor/laravel/framework/src/Illuminate/Queue/Worker.php(10): Illuminate\\Queue\\Worker->process()',
            '/app/artisan(16): Illuminate\\Foundation\\Application->handleCommand(Object(Symfony\\Component\\Console\\Input\\ArgvInput))',
            '/app/public/index.php(17): Illuminate\\Foundation\\Application->handleRequest()',
        ]));

        expect(monologRecordService()->exception($record)?->location)->toBeNull();
    });

    it('keeps a location outside the application absolute', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', 'Worker died', '/app-old/Foo.php:3'));

        expect(monologRecordService()->exception($record)?->location)->toBe('/app-old/Foo.php:3');
    });

    it('reads the places of a trace written on Windows as paths with slashes', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', 'Report failed', 'C:\app\vendor\guzzlehttp\promises\src\Promise.php:251', [
            'C:\app\app\Services\ReportBuilder.php(462): GuzzleHttp\Promise\Promise->wait()',
            "C:\\app\\public\\index.php(17): require('...')",
        ]));

        expect(monologRecordService(basePath: 'C:\app')->exception($record))
            ->thrownAt->toBe('C:/app/vendor/guzzlehttp/promises/src/Promise.php:251')
            ->frames->toBe(['C:/app/app/Services/ReportBuilder.php:462', 'C:/app/public/index.php:17'])
            ->location->toBe('app/Services/ReportBuilder.php:462');
    });

    it('leaves out a cause it cannot read', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', 'Sync failed', '/app/app/Foo.php:12', causes: "\n[previous exception] [object] (App\\Foo\n".exceptionLogCause('PDOException', 'Column not found', '/app/app/Bar.php:3')));

        expect(array_map(static fn (MonologExceptionDto $cause): string => $cause->class, monologRecordService()->exception($record)->causes ?? []))->toBe(['PDOException']);
    });

    it('reads no exception from a record without one or with one it cannot read', function (string $written): void {
        expect(monologRecordService()->exception(writtenMonologRecord($written)))->toBeNull();
    })->with([
        'without one' => [monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Payment failed')],
        'cut off' => ["[2026-11-05 10:00:00] production.ERROR: Worker died {\"exception\":\"[object] (App\\\\Foo\n"],
    ]);
});

describe('shorten', function (): void {
    it('cuts each trace of a reported exception down to frame #0 and the frames outside vendor, masked', function (): void {
        $record = writtenMonologRecord(monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail to jane@example.com bounced', [
            "/app/vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php(36): App\\Services\\FooService->run('jane@exam...')",
            '/app/vendor/laravel/framework/src/Illuminate/Container/Util.php(43): Vendor\\Container\\Invoker::{closure}()',
            '/app/vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php(96): Vendor\\Container\\Util::unwrapIfClosure(Object(Closure))',
            "/app/app/Http/Controllers/FooController.php(15): Vendor\\Container\\Invoker::call('Some Nick')",
            '[internal function]: App\\Http\\Controllers\\FooController->__invoke()',
        ], previous: [
            "/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php(406): PDO->prepare('select * from `...')",
            '/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php(820): Illuminate\\Database\\Connection->runQueryCallback()',
            '/app/app/Services/FooService.php(10): Illuminate\\Database\\Connection->select()',
        ]));

        expect(monologRecordService()->shorten($record))->toEqual(new LogEntryDto('2026-11-05 10:00:00', 'error', implode("\n", [
            '[2026-11-05 10:00:00] production.ERROR: Mail to [email] bounced {"userId":"[user]","exception":"[object] (RuntimeException(code: 0): Mail to [email] bounced at /app/app/Services/FooService.php:12)',
            '[stacktrace]',
            "#0 /app/vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php(36): App\\Services\\FooService->run('…')",
            '… 2 vendor frames',
            "#3 /app/app/Http/Controllers/FooController.php(15): Vendor\\Container\\Invoker::call('…')",
            '… 1 vendor frame',
            '[previous exception] [object] (PDOException(code: 42S22): Column not found at /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:406)',
            '[stacktrace]',
            "#0 /app/vendor/laravel/framework/src/Illuminate/Database/Connection.php(406): PDO->prepare('…')",
            '… 1 vendor frame',
            '#2 /app/app/Services/FooService.php(10): Illuminate\\Database\\Connection->select()',
            '"} ',
        ])));
    });

    it('counts the vendor frames that end a record cut short', function (): void {
        $record = writtenMonologRecord("[2026-11-05 10:00:00] production.ERROR: Queue worker crashed\n[stacktrace]\n#0 /app/app/Jobs/FooJob.php(12): App\\Jobs\\FooJob->handle()\n#1 /app/vendor/laravel/framework/src/Illuminate/Queue/Worker.php(10): App\\Jobs\\FooJob->fire()\n");

        expect(explode("\n", monologRecordService()->shorten($record)->text))->toBe([
            '[2026-11-05 10:00:00] production.ERROR: Queue worker crashed',
            '[stacktrace]',
            '#0 /app/app/Jobs/FooJob.php(12): App\\Jobs\\FooJob->handle()',
            '… 1 vendor frame',
        ]);
    });

    it('cuts the vendor frames of a trace written on Windows', function (): void {
        $record = writtenMonologRecord(exceptionLogRecord('2026-11-05 10:00:00', 'RuntimeException', 'Report failed', 'C:\app\app\Services\ReportBuilder.php:12', [
            'C:\app\vendor\laravel\framework\src\Illuminate\Container\BoundMethod.php(36): App\Services\ReportBuilder->run()',
            'C:\app\vendor\laravel\framework\src\Illuminate\Container\Util.php(43): Vendor\Container\Invoker::{closure}()',
            'C:\app\app\Http\Controllers\ReportController.php(15): Vendor\Container\Util::unwrapIfClosure()',
        ]));

        expect(monologRecordService(basePath: 'C:\app')->shorten($record)->text)
            ->toContain('BoundMethod.php(36)', "… 1 vendor frame\n", 'ReportController.php(15)')
            ->not->toContain('Util.php(43)');
    });

    it('leaves out a line of only whitespace', function (): void {
        $record = writtenMonologRecord("[2026-11-05 10:00:00] production.ERROR: Queue worker crashed\n \t\n#0 /app/app/Jobs/FooJob.php(12): App\\Jobs\\FooJob->handle()\n");

        expect(explode("\n", monologRecordService()->shorten($record)->text))->toBe([
            '[2026-11-05 10:00:00] production.ERROR: Queue worker crashed',
            '#0 /app/app/Jobs/FooJob.php(12): App\\Jobs\\FooJob->handle()',
        ]);
    });

    it('cuts a stack frame at the configured length', function (): void {
        $record = writtenMonologRecord(monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Queue worker crashed', ['/app/app/Jobs/FooJob.php(12): App\\Jobs\\FooJob->handle()']));

        expect(explode("\n", monologRecordService(logLimits(frameCharacters: 10))->shorten($record)->text)[2])->toBe('#0 /app/ap…');
    });

    it('cuts a long line short', function (): void {
        $record = writtenMonologRecord(monologLogRecord('2026-11-05 10:00:00', 'ERROR', str_repeat('x', 3_000)));

        expect(monologRecordService()->shorten($record)->text)->toHaveLength(logLimits()->lineCharacters + 1)
            ->toEndWith('x…');
    });

    it('cuts an entry at the configured length', function (): void {
        $record = writtenMonologRecord(monologLogRecord('2026-11-05 10:00:00', 'ERROR', 'Mail timed out'));

        expect(monologRecordService(logLimits(entryCharacters: 20))->shorten($record)->text)->toBe('[2026-11-05 10:00:00…');
    });
});

it('cuts an exception as PHP writes it short and masks it as the text of a record', function (): void {
    $exception = "RuntimeException: Mail to jane@example.com timed out in /app/app/Jobs/SendMailJob.php:31\nStack trace:\n"
        ."#0 /app/vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php(36): App\\Jobs\\SendMailJob->handle()\n"
        ."#1 /app/vendor/laravel/framework/src/Illuminate/Container/Util.php(43): Vendor\\Container\\Invoker::{closure}()\n"
        ."#2 /app/app/Jobs/Middleware/Throttle.php(20): App\\Jobs\\Middleware\\Throttle->handle('jane-doe')\n"
        ."#3 {main}\n\nNext App\\Exceptions\\ReportException: ".str_repeat('x', 40);

    expect(monologRecordService(logLimits(lineCharacters: 30))->shortenException($exception))->toBe(implode("\n", [
        'RuntimeException: Mail to [ema…',
        'Stack trace:',
        '#0 /app/vendor/laravel/framework/src/Illuminate/Container/BoundMethod.php(36): App\\Jobs\\SendMailJob->handle()',
        '… 1 vendor frame',
        "#2 /app/app/Jobs/Middleware/Throttle.php(20): App\\Jobs\\Middleware\\Throttle->handle('…')",
        'Next App\\Exceptions\\ReportExce…',
    ]));
});

it('reads an exception as PHP prints it', function (): void {
    $exception = monologRecordService(basePath: dirname(__DIR__, 3))->printedException((string) new RuntimeException("Sync failed in 3 steps:\nthe API said no", 0, new LogicException('No route')));

    expect($exception)->class->toBe('RuntimeException')
        ->message->toBe("Sync failed in 3 steps:\nthe API said no")
        ->location->toStartWith('tests/Unit/Logs/MonologRecordServiceTest.php:')
        ->causes->toBeEmpty();
});

it('reads the parts of a printed exception', function (string $printed, string $class, string $message, string $thrownAt, array $frames, ?string $location): void {
    expect(monologRecordService()->printedException($printed))
        ->class->toBe($class)
        ->message->toBe($message)
        ->thrownAt->toBe($thrownAt)
        ->frames->toBe($frames)
        ->location->toBe($location);
})->with([
    'thrown in the application' => [printedException(), 'RuntimeException', 'Orders timed out', '/app/app/Services/OrderClient.php:41', [], 'app/Services/OrderClient.php:41'],
    'thrown in vendor' => [
        printedException(thrownAt: '/app/vendor/guzzle/Promise.php:7', frames: ['/app/vendor/guzzle/Promise.php(3): wait()', '[internal function]: run()', '/app/app/Jobs/SyncOrders.php(12): handle()']),
        'RuntimeException', 'Orders timed out', '/app/vendor/guzzle/Promise.php:7', ['/app/vendor/guzzle/Promise.php:3', '/app/app/Jobs/SyncOrders.php:12'], 'app/Jobs/SyncOrders.php:12',
    ],
    'without a message' => [printedException(message: ''), 'RuntimeException', '', '/app/app/Services/OrderClient.php:41', [], 'app/Services/OrderClient.php:41'],
    'with causes' => [
        printedException('App\OrderException', 'Sync failed', '/app/app/Jobs/SyncOrders.php:20', cause: printedException('LogicException', 'Second', cause: printedException('PDOException', 'First', frames: ['/app/app/First.php(1): query()']))),
        'App\OrderException', 'Sync failed', '/app/app/Jobs/SyncOrders.php:20', [], 'app/Jobs/SyncOrders.php:20',
    ],
    'without a trace' => ['RuntimeException: Failed in /app/app/Foo.php:3', 'RuntimeException', 'Failed', '/app/app/Foo.php:3', [], 'app/Foo.php:3'],
    'around another printed one' => [
        printedException(message: 'Sync failed: '.printedException('LogicException', 'No route', '/app/app/Bar.php:1', ['/app/app/Bar.php(2): bar()'])),
        'RuntimeException', "Sync failed: LogicException: No route in /app/app/Bar.php:1\nStack trace:\n#0 /app/app/Bar.php(2): bar()\n#1 {main}", '/app/app/Services/OrderClient.php:41', [], 'app/Services/OrderClient.php:41',
    ],
]);

it('reads no exception from any other text', function (string $text): void {
    expect(monologRecordService()->printedException($text))->toBeNull();
})->with([
    'a sentence' => 'The order was lost',
    'an empty one' => '',
    'one cut short in its message' => 'RuntimeException: Orders timed',
    'a line after the place it was thrown' => "RuntimeException: Failed in /app/app/Foo.php:3\n",
]);

it('names the limits it cuts at', function (): void {
    expect(monologRecordService(logLimits(entryCharacters: 4_321, lineCharacters: 1_234, frameCharacters: 99))->shorteningNote())
        ->toBe('A line is cut at 1,234 characters, a stack frame at 99 and an entry at 4,321.');
});
