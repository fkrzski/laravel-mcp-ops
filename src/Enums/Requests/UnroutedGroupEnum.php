<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Requests;

/**
 * The two groups of the requests no route of the application takes, split by status so that neither hides the other.
 */
enum UnroutedGroupEnum: string
{
    /** Answered below 400: mostly the files of public/, which the web server serves without PHP. */
    case Below400 = 'below_400';

    /** Answered with 400 and above: mostly 404 and 405 to paths no route takes, such as those scanners probe. */
    case From400 = 'from_400';

    public static function of(int $status): self
    {
        return $status < 400 ? self::Below400 : self::From400;
    }
}
