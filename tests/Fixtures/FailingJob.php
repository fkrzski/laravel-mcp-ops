<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;
use RuntimeException;

final class FailingJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $customer,
    ) {}

    public function handle(): never
    {
        throw new RuntimeException('Sync failed after 3 tries', 0, new LogicException('No route'));
    }
}
