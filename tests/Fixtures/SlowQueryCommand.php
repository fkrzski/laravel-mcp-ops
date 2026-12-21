<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SlowQueryCommand extends Command
{
    protected $signature = 'reports:slow {--fail}';

    public function handle(): int
    {
        DB::connection()->logQuery('select * from `reports`', [], 1_500.0);

        if ($this->option('fail') === true) {
            throw new RuntimeException('Report failed');
        }

        return self::SUCCESS;
    }
}
