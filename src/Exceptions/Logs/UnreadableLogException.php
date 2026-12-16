<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Exceptions\Logs;

use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use RuntimeException;

/**
 * A log source without any file yet, or with a file the application cannot read whole.
 */
final class UnreadableLogException extends RuntimeException
{
    public static function withoutZlib(LogSource $source, string $file): self
    {
        return new self("Reading {$file} of {$source->name}, which is gzipped, needs the zlib extension of PHP.");
    }

    public static function damaged(LogSource $source, string $file): self
    {
        return new self("{$file} of {$source->name} is a damaged gzip file, which cannot be inflated.");
    }

    public static function missing(LogSource $source): self
    {
        return new self("No log file of {$source->name} exists yet. Check mcp-ops.sources.{$source->name}.path.");
    }

    public static function unreadable(LogSource $source, string $file): self
    {
        return new self("The application may not read {$file} of {$source->name}. Check the file permissions or mcp-ops.sources.{$source->name}.path.");
    }

    public static function shortened(string $file): self
    {
        return new self("{$file} got shorter while it was read, through copytruncate or a truncation. Read it again.");
    }
}
