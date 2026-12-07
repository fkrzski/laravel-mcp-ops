<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Console\Command;

/**
 * A command scheduled by its class, which takes its description from it.
 */
final class SendReportsCommand extends Command
{
    protected $signature = 'reports:send';

    protected $description = 'Send the daily reports';
}
