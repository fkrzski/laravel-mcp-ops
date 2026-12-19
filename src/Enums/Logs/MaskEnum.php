<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

enum MaskEnum: string
{
    case Secrets = 'secrets';
    case Emails = 'emails';
    case IpAddresses = 'ip_addresses';
    case UserIds = 'user_ids';
    case SqlValues = 'sql_values';
    case CallArguments = 'call_arguments';
}
