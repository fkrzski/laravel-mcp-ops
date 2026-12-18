<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Console\Command;

final class SendReportsCommand extends Command
{
    protected $signature = 'reports:send';

    protected $description = 'Send the daily reports';
}
