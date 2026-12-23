<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use PDO;

/**
 * Quotes a backslash as the driver of a session does that takes it for an escape, or for none.
 */
final class QuotingPdo extends PDO
{
    public int $asked = 0;

    /** Opens no database, as not every PHP has a driver to open one with. */
    public function __construct(private readonly string|false $backslash) {}

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        $this->asked++;

        return $this->backslash;
    }
}
