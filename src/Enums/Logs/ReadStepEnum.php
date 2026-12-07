<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Enums\Logs;

/**
 * What a read of a log source does after handing a record over.
 */
enum ReadStepEnum
{
    /** Reads the next, older record. */
    case Continue;

    /** Stops without the record, so the cursor of the read starts the next page with it. */
    case StopBefore;

    /** Stops with the record as the last one, so the cursor of the read starts the next page after it. */
    case StopAfter;
}
