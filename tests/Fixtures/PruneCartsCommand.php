<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Console\Command;

/**
 * A command scheduled by its class without a description of its own.
 */
final class PruneCartsCommand extends Command
{
    protected $signature = 'carts:prune';
}
