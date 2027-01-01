<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Support\Logs\CaddyFormat;

mutates(CaddyFormat::class);

it('reads a handled request without its address, headers or query string', function (): void {
    $line = rtrim(caddyLogLine('2026-11-05 10:00:00', 'post', '/users?page=2&token=SECRET123', 201, 0.25), "\n");

    expect(new CaddyFormat()->time($line))->toBe('2026-11-05 10:00:00')
        ->and(logFormatRecords(new CaddyFormat, [$line]))->toEqual([[[0, strlen($line) + 1], new HandledRequestDto('2026-11-05', '10:00:00', 'POST', '/users', 201, 0.25, 5_120)]]);
});

it('tells no time of a line of the server that is no handled request', function (): void {
    expect(new CaddyFormat()->time('{"level":"info","ts":1793872800.5,"logger":"http.log.server","msg":"server running","name":"srv0"}'))->toBeNull();
});

it('counts the other lines of the server towards the handled request above them, and skips those above the first', function (): void {
    $running = '   INFO  Server running on [http://0.0.0.0:8010].';
    $old = rtrim(caddyLogLine('2026-11-05 10:00:00'), "\n");
    $other = '{"level":"info","ts":1793872800.5,"logger":"http.log.server","msg":"server running","name":"srv0"}';
    $new = rtrim(caddyLogLine('2026-11-05 11:00:00', status: 500), "\n");
    $oldStart = strlen($running) + 1;
    $newStart = $oldStart + strlen($old.$other) + 2;

    expect(logFormatRecords(new CaddyFormat, [$running, $old, $other, $new]))->toEqual([
        [[$newStart, $newStart + strlen($new) + 1], new HandledRequestDto('2026-11-05', '11:00:00', 'GET', '/', 500, 0.012_34, 5_120)],
        [[$oldStart, $newStart], new HandledRequestDto('2026-11-05', '10:00:00', 'GET', '/', 200, 0.012_34, 5_120)],
    ]);
});
