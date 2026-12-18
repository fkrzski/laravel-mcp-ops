<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Requests;

enum UnroutedGroupEnum: string
{
    case Below400 = 'below_400';

    case From400 = 'from_400';

    public static function of(int $status): self
    {
        return $status < 400 ? self::Below400 : self::From400;
    }
}
