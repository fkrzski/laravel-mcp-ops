<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogCursorException;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogCursor;

mutates(LogCursor::class);

it('reads back the inode and the offset it was made from', function (int $inode, int $before): void {
    $cursor = LogCursor::fromToken(new LogCursor($inode, $before)->token());

    expect([$cursor->inode, $cursor->before])->toBe([$inode, $before]);
})->with([
    'an offset' => [1_234_567, 1_234],
    'the start of the file' => [1_234_567, 0],
    'the first inode' => [0, 1_234],
]);

it('rejects a token it did not make', function (string $token): void {
    LogCursor::fromToken($token);
})->throws(InvalidLogCursorException::class, 'The cursor is not a nextCursor of this tool. Start again without it.')->with([
    'not base64' => '%%%',
    'base64 with a character outside it' => '*'.base64_encode('{"inode":12,"before":1}'),
    'not JSON' => base64_encode('nope'),
    'not an object' => base64_encode('"laravel.log"'),
    'without an inode' => base64_encode('{"before":1}'),
    'with an inode that is not a number' => base64_encode('{"inode":"12","before":1}'),
    'with a negative inode' => base64_encode('{"inode":-1,"before":1}'),
    'without an offset' => base64_encode('{"inode":12}'),
    'with an offset that is not a number' => base64_encode('{"inode":12,"before":"1"}'),
    'with a negative offset' => base64_encode('{"inode":12,"before":-1}'),
    'of a file name, as cursors were made before' => base64_encode('{"file":"laravel.log","before":1}'),
]);
