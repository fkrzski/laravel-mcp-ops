<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Logs;

use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogCursorException;
use JsonException;

/**
 * Where the next, older page of log entries starts: the file, by its inode so a rotation that renames it keeps it, and the byte offset its entries start before.
 */
final readonly class LogCursor
{
    private const string MALFORMED = 'The cursor is not a nextCursor of this tool. Start again without it.';

    public function __construct(public int $inode, public int $before)
    {
        if ($inode < 0 || $before < 0) {
            throw new InvalidLogCursorException(self::MALFORMED);
        }
    }

    /**
     * @throws InvalidLogCursorException
     */
    public static function fromToken(string $token): self
    {
        try {
            $cursor = json_decode((string) base64_decode($token, true), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidLogCursorException(self::MALFORMED);
        }

        if (! is_array($cursor) || ! is_int($cursor['inode'] ?? null) || ! is_int($cursor['before'] ?? null)) {
            throw new InvalidLogCursorException(self::MALFORMED);
        }

        return new self($cursor['inode'], $cursor['before']);
    }

    public function token(): string
    {
        return base64_encode(json_encode(['inode' => $this->inode, 'before' => $this->before], JSON_THROW_ON_ERROR));
    }
}
