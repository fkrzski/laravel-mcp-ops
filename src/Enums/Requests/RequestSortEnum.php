<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Requests;

/**
 * The orders the requests tool lists its groups in, all highest first.
 */
enum RequestSortEnum: string
{
    /** The slowest requests at the 95th percentile. */
    case P95 = 'p95';

    /** The most requests. */
    case Count = 'count';

    /** The most server errors, the requests that ended in 5xx. */
    case Errors = 'errors';
}
