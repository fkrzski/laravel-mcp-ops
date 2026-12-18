<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Console\Command;

final class PruneCartsCommand extends Command
{
    protected $signature = 'carts:prune';
}
