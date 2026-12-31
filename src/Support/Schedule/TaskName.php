<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Schedule;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;

final readonly class TaskName
{
    /**
     * What schedule:run writes between the brackets of the Running line of the task, which tells its runs apart from those of the others.
     */
    public static function of(Event $event, string $basePath): string
    {
        if ($event instanceof CallbackEvent) {
            $name = $event->getSummaryForDisplay();
        } else {
            /** @var string $command */
            $command = $event->command;
            // As ScheduleRunCommand::runEvent() writes it, before the console's EnsureRelativePaths mutator.
            $name = trim(str_replace(Artisan::phpBinary(), '', $command));
        }

        return str_replace($basePath.'/', '', $name);
    }
}
