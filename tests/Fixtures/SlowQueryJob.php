<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SlowQueryJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly bool $fails = false,
    ) {}

    public function handle(): void
    {
        DB::connection()->logQuery('select * from `orders` where `id` = ?', [42], 1_500.0);

        if ($this->fails) {
            throw new RuntimeException('Sync failed');
        }
    }
}
