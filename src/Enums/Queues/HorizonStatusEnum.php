<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Queues;

/**
 * The state of Horizon as its dashboard tells it.
 */
enum HorizonStatusEnum: string
{
    /** At least one master supervisor works the queues. */
    case Running = 'running';

    /** Every master supervisor is paused, so no job runs. */
    case Paused = 'paused';

    /** No master supervisor sent a heartbeat in the last 14 seconds, so Horizon is not running. */
    case Inactive = 'inactive';
}
