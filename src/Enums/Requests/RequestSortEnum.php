<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Requests;

enum RequestSortEnum: string
{
    case P95 = 'p95';

    case Count = 'count';

    case Errors = 'errors';
}
