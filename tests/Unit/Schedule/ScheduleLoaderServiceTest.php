<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledEventDto;
use Fkrzski\LaravelMcpOps\Services\Schedule\ScheduleLoaderService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;

mutates(ScheduleLoaderService::class);

beforeEach(function (): void {
    $this->routesDirectory = logDirectory();
});

afterEach(function (): void {
    File::deleteDirectory($this->routesDirectory);
});

/**
 * @return list<ScheduledEventDto>
 */
function loadScheduledEvents(): array
{
    return app(ScheduleLoaderService::class)->events();
}

/**
 * What the console kernel keeps of the commands its route files define.
 */
function kernelCommands(): mixed
{
    return new ReflectionProperty(Kernel::class, 'kernelCommands')->getValue(app(ConsoleKernel::class));
}

it('loads the tasks of the command route files, which only the console kernel loads', function (): void {
    scheduleRoutes($this->routesDirectory, <<<'PHP'
        Schedule::command('inspire')->hourly()->description('Show a quote');
        Schedule::command('queue:prune-failed', ['--hours' => 720])->daily();
        Schedule::command(Tests\Fixtures\SendReportsCommand::class)->dailyAt('03:00');
        Schedule::command(Tests\Fixtures\PruneCartsCommand::class)->everyFiveMinutes();
        Schedule::exec('node '.base_path().'/scripts/report.js')->weekly();
        Schedule::call(static fn (): null => null)->name('Prune [stale] carts')->everyTenMinutes();
        Schedule::call(static fn (): null => null)->everyFifteenMinutes();
        Schedule::job('Acme\Jobs\SendNewsletterJob')->daily();
        PHP);

    expect(app(Schedule::class)->events())->toBeEmpty()
        ->and(loadScheduledEvents())->toEqual([
            scheduledEvent(artisanLogKey('inspire'), description: 'Show a quote', command: 'php artisan inspire', expression: '0 * * * *'),
            scheduledEvent(artisanLogKey('queue:prune-failed --hours=720'), command: 'php artisan queue:prune-failed --hours=720', expression: '0 0 * * *'),
            scheduledEvent(artisanLogKey('reports:send'), description: 'Send the daily reports', command: 'php artisan reports:send', expression: '0 3 * * *'),
            scheduledEvent(artisanLogKey('carts:prune'), command: 'php artisan carts:prune', expression: '*/5 * * * *'),
            // The console makes the paths in its lines relative to the application.
            scheduledEvent('node scripts/report.js', command: 'node '.base_path().'/scripts/report.js', expression: '0 0 * * 0'),
            scheduledEvent('Prune [stale] carts', description: 'Prune [stale] carts', expression: '*/10 * * * *'),
            scheduledEvent('Callback', description: 'Callback', expression: '*/15 * * * *'),
            scheduledEvent('Acme\Jobs\SendNewsletterJob', description: 'Acme\Jobs\SendNewsletterJob', expression: '0 0 * * *'),
        ])
        // toEqual() takes an empty description for none.
        ->and(array_column(loadScheduledEvents(), 'description'))->toBe(['Show a quote', null, 'Send the daily reports', null, null, 'Prune [stale] carts', 'Callback', 'Acme\Jobs\SendNewsletterJob']);
});

it('keeps the flags of each task', function (): void {
    scheduleRoutes($this->routesDirectory, <<<'PHP'
        Schedule::command('reports:send')->withoutOverlapping()->onOneServer()->runInBackground()->environments(['production', 'staging']);
        PHP);

    expect(loadScheduledEvents())->toEqual([
        scheduledEvent(artisanLogKey('reports:send'), command: 'php artisan reports:send', withoutOverlapping: true, onOneServer: true, inBackground: true, environments: ['production', 'staging']),
    ]);
});

it('flags the tasks with conditions without calling them', function (string $condition, bool $filtered): void {
    scheduleRoutes($this->routesDirectory, "Schedule::command('reports:send'){$condition};");

    expect(loadScheduledEvents()[0]->filtered)->toBe($filtered);
})->with([
    'when' => ["->when(static fn (): bool => throw new LogicException('called'))", true],
    'skip' => ["->skip(static fn (): bool => throw new LogicException('called'))", true],
    'a value' => ['->when(false)', true],
    'an invokable' => ['->when(new Tests\Fixtures\MaintenanceWindow())', true],
    'a time window' => ["->between('8:00', '17:00')", true],
    'a condition after the overlap guard' => ['->withoutOverlapping()->skip(new Tests\\Fixtures\\MaintenanceWindow())', true],
    'only the overlap guard' => ['->withoutOverlapping()', false],
    'none' => ['', false],
]);

it('reads the cron expression in the timezone of the task', function (string $timezone, string $expected): void {
    scheduleRoutes($this->routesDirectory, "Schedule::command('reports:send')->dailyAt('03:00'){$timezone};");

    expect(loadScheduledEvents()[0]->timezone)->toBe($expected);
})->with([
    'of the schedule' => ['', 'UTC'],
    'a name' => ["->timezone('Europe/Warsaw')", 'Europe/Warsaw'],
    'an object' => ["->timezone(new DateTimeZone('America/New_York'))", 'America/New_York'],
    'none, so the one of PHP' => ['->timezone(null)', 'UTC'],
]);

it('builds its Schedule as the application does', function (): void {
    config(['app.schedule_timezone' => 'Asia/Tokyo']);
    $hooks = 0;
    app()->afterResolving(Schedule::class, static function (Schedule $schedule) use (&$hooks): void {
        $hooks++;
        $schedule->command('package:sync')->daily();
    });

    expect(loadScheduledEvents())->toEqual([scheduledEvent(artisanLogKey('package:sync'), command: 'php artisan package:sync', expression: '0 0 * * *', timezone: 'Asia/Tokyo')])
        ->and($hooks)->toBe(1);
});

it('skips a route file that is not there', function (): void {
    app(ConsoleKernel::class)->addCommandRoutePaths([$this->routesDirectory.'/missing.php']);

    expect(loadScheduledEvents())->toBeEmpty();
});

it('loads the tasks once per process, so an Octane worker never loads them twice', function (): void {
    scheduleRoutes($this->routesDirectory, "Schedule::command('reports:send');");
    $loaded = loadScheduledEvents();
    scheduleRoutes($this->routesDirectory, "Schedule::command('carts:prune');");

    expect(loadScheduledEvents())->toBe($loaded);

    ScheduleLoaderService::flush();

    expect(loadScheduledEvents())->toEqual([scheduledEvent(artisanLogKey('carts:prune'), command: 'php artisan carts:prune')]);
});

it('leaves no Schedule behind when the application had none', function (): void {
    scheduleRoutes($this->routesDirectory, "Schedule::command('reports:send');");

    expect(loadScheduledEvents())->toHaveCount(1)
        ->and(new ReflectionProperty(Container::class, 'instances')->getValue(app()))->not->toHaveKey(Schedule::class)
        ->and(app(Schedule::class)->events())->toBeEmpty()
        ->and(ScheduleFacade::events())->toBeEmpty();
});

it('puts back the Schedule the application had, untouched', function (): void {
    scheduleRoutes($this->routesDirectory, "Schedule::command('reports:send');");
    // As an Octane worker that resolved it on boot and shares it with every request.
    $applicationSchedule = app(Schedule::class);
    ScheduleFacade::command('own:task');

    expect(loadScheduledEvents())->toEqual([scheduledEvent(artisanLogKey('reports:send'), command: 'php artisan reports:send')])
        ->and(app(Schedule::class))->toBe($applicationSchedule)
        ->and(ScheduleFacade::getFacadeRoot())->toBe($applicationSchedule)
        ->and($applicationSchedule->events())->toHaveCount(1);
});

it('leaves the commands of the console kernel as they were', function (): void {
    scheduleRoutes($this->routesDirectory, <<<'PHP'
        Artisan::command('carts:prune', static fn (): null => null)->purpose('Prune the carts');
        Artisan::command('reports:send', static fn (): null => null)->daily();
        PHP);
    $commands = kernelCommands();

    expect(loadScheduledEvents())->toEqual([scheduledEvent(artisanLogKey('reports:send'), command: 'php artisan reports:send', expression: '0 0 * * *')])
        ->and(kernelCommands())->toBe($commands);
});

it('puts everything back when a route file fails', function (): void {
    scheduleRoutes($this->routesDirectory, <<<'PHP'
        Artisan::command('carts:prune', static fn (): null => null);
        Schedule::command('reports:send');
        throw new RuntimeException('The route file is broken.');
        PHP);
    $applicationSchedule = app(Schedule::class);
    $commands = kernelCommands();

    expect(loadScheduledEvents(...))->toThrow(RuntimeException::class, 'The route file is broken.')
        ->and(app(Schedule::class))->toBe($applicationSchedule)
        ->and($applicationSchedule->events())->toBeEmpty()
        ->and(ScheduleFacade::events())->toBeEmpty()
        ->and(kernelCommands())->toBe($commands);
});
