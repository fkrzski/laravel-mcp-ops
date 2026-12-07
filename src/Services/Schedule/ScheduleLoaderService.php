<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Schedule;

use Closure;
use DateTimeZone;
use Fkrzski\LaravelMcpOps\Dto\Schedule\ScheduledEventDto;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\ManagesAttributes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernelContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Facade;
use ReflectionFunction;
use ReflectionProperty;

/**
 * Loads the tasks of the application's scheduler in this process, as schedule:list sees them, for the schedule MCP tool.
 *
 * Only the console kernel loads routes/console.php, so in an HTTP request the Schedule is empty. This loads the
 * command route files into a Schedule of its own and puts back the one the application had, so neither the
 * Schedule nor the console kernel keeps anything of the load.
 */
final class ScheduleLoaderService
{
    /**
     * Loaded once per process: an Octane worker serves many requests, and the tasks only change with a deploy, which restarts it.
     *
     * @var list<ScheduledEventDto>|null
     */
    private static ?array $events = null;

    public function __construct(private readonly Application $app) {}

    /**
     * @return list<ScheduledEventDto> In the order the application defines them.
     */
    public function events(): array
    {
        return self::$events ??= $this->load();
    }

    /**
     * @internal Forgets the tasks loaded, so the next call loads them again.
     */
    public static function flush(): void
    {
        self::$events = null;
    }

    /**
     * @return list<ScheduledEventDto>
     */
    private function load(): array
    {
        // Laravel resolves the Schedule through this kernel too, so it is always one of the framework's.
        /** @var ConsoleKernel $kernel */
        $kernel = $this->app->make(ConsoleKernelContract::class);
        $kernelCommands = new ReflectionProperty(ConsoleKernel::class, 'kernelCommands');
        $commands = $kernelCommands->getValue($kernel);
        $applicationSchedule = $this->app->resolved(Schedule::class) ? $this->app->make(Schedule::class) : null;

        // The Schedule facade hands out what it resolved before, so it has to resolve the new Schedule too.
        $this->app->forgetInstance(Schedule::class);
        Facade::clearResolvedInstance(Schedule::class);

        try {
            // Resolved like the application's own, so the kernel's schedule() and the packages that hook into the Schedule add their tasks.
            $schedule = $this->app->make(Schedule::class);

            /** @var list<string> $routes */
            $routes = new ReflectionProperty(ConsoleKernel::class, 'commandRoutePaths')->getValue($kernel);

            foreach ($routes as $route) {
                if (is_file($route)) {
                    (static function (string $route): void {
                        require $route;
                    })($route);
                }
            }

            $events = [];

            foreach ($schedule->events() as $event) {
                $events[] = $this->describe($event);
            }

            return $events;
        } finally {
            $this->app->forgetInstance(Schedule::class);

            if ($applicationSchedule instanceof Schedule) {
                $this->app->instance(Schedule::class, $applicationSchedule);
            }

            Facade::clearResolvedInstance(Schedule::class);

            // Artisan::command() in a route file registers its command on the kernel.
            $kernelCommands->setValue($kernel, $commands);
        }
    }

    private function describe(Event $event): ScheduledEventDto
    {
        if ($event instanceof CallbackEvent) {
            $summary = $event->getSummaryForDisplay();

            return $this->definition($event, description: $summary, command: null, logKey: $summary);
        }

        /** @var string $command */
        $command = $event->command;

        // A command scheduled by its class takes the description of the command, which may be empty.
        $description = is_string($event->description) && $event->description !== '' ? $event->description : null;

        // As ScheduleRunCommand::runEvent() writes it.
        return $this->definition($event, $description, Event::normalizeCommand($command), trim(str_replace(Artisan::phpBinary(), '', $command)));
    }

    /**
     * @param  string  $logKey  As schedule:run writes it, before the console's EnsureRelativePaths mutator.
     */
    private function definition(Event $event, ?string $description, ?string $command, string $logKey): ScheduledEventDto
    {
        /** @var list<string> $environments */
        $environments = $event->environments;

        return new ScheduledEventDto(
            description: $description,
            command: $command,
            logKey: str_replace($this->app->basePath().'/', '', $logKey),
            expression: $event->expression,
            timezone: $event->timezone instanceof DateTimeZone ? $event->timezone->getName() : $event->timezone ?? date_default_timezone_get(),
            withoutOverlapping: $event->withoutOverlapping,
            onOneServer: $event->onOneServer,
            inBackground: $event->runInBackground,
            environments: $environments,
            filtered: $this->isFiltered($event),
        );
    }

    /**
     * Whether a when() or skip() callback decides on each run; withoutOverlapping() adds one of its own, which is no condition of the application.
     */
    private function isFiltered(Event $event): bool
    {
        foreach (['filters', 'rejects'] as $property) {
            /** @var list<callable> $callbacks */
            $callbacks = new ReflectionProperty(Event::class, $property)->getValue($event);

            foreach ($callbacks as $callback) {
                if (! $callback instanceof Closure || ! str_starts_with(new ReflectionFunction($callback)->getName(), '{closure:'.ManagesAttributes::class.'::withoutOverlapping()')) {
                    return true;
                }
            }
        }

        return false;
    }
}
