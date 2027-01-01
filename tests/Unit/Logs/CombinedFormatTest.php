<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Logs\HandledRequestDto;
use Fkrzski\LaravelMcpOps\Enums\Logs\DurationUnitEnum;
use Fkrzski\LaravelMcpOps\Support\Logs\CombinedFormat;

mutates(CombinedFormat::class, DurationUnitEnum::class);

it('reads a request without its address, user, referer, user agent or query string', function (): void {
    $line = rtrim(combinedLogLine('2026-11-05 10:00:00', 'POST', '/users?page=2&token=SECRET123', 201), "\n");

    expect(new CombinedFormat()->time($line))->toBe('2026-11-05 10:00:00')
        ->and(logFormatRecords(new CombinedFormat, [$line]))->toEqual([[[0, strlen($line) + 1], new HandledRequestDto('2026-11-05', '10:00:00', 'POST', '/users', 201, null, 5_120)]]);
});

it('dates a request in the timezone of the application from the offset of its time', function (): void {
    $line = '203.0.113.7 - - [05/Nov/2026:00:30:00 +0100] "GET / HTTP/1.1" 200 512 "-" "curl/8.5.0"';

    expect(new CombinedFormat()->time($line))->toBe('2026-11-04 23:30:00')
        ->and(logFormatRecords(new CombinedFormat, [$line])[0][1])->toHaveProperties(['day' => '2026-11-04', 'time' => '23:30:00']);
});

it('reads the method in upper case, as Laravel routes it', function (): void {
    expect(logFormatRecords(new CombinedFormat, [rtrim(combinedLogLine('2026-11-05 10:00:00', 'get'), "\n")])[0][1]->method)->toBe('GET');
});

it('reads a size of - as none', function (): void {
    expect(logFormatRecords(new CombinedFormat, [rtrim(combinedLogLine('2026-11-05 10:00:00', status: 304, size: '-'), "\n")])[0][1]->size)->toBeNull();
});

it('reads the fields up to the size of the formats that start as combined does, and passes over the rest', function (string $line): void {
    expect(logFormatRecords(new CombinedFormat, [$line]))->toEqual([[[0, strlen($line) + 1], new HandledRequestDto('2026-11-05', '10:00:00', 'GET', '/orders', 200, null, 5_120)]]);
})->with([
    'common' => '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "GET /orders HTTP/1.0" 200 5120',
    'combined' => '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "GET /orders HTTP/1.1" 200 5120 "-" "curl/8.5.0"',
    "nginx's main" => '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "GET /orders HTTP/2.0" 200 5120 "-" "curl/8.5.0" "198.51.100.4"',
    "Apache's combinedio" => '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "GET /orders HTTP/1.1" 200 5120 "-" "curl/8.5.0" 431 5419',
]);

it('reads the last field as the time the server took, in the unit of the source', function (DurationUnitEnum $unit, string $line, float $duration): void {
    expect(logFormatRecords(new CombinedFormat($unit), [$line])[0][1]->duration)->toBe($duration);
})->with([
    "nginx's \$request_time" => [DurationUnitEnum::Seconds, rtrim(combinedLogLine('2026-11-05 10:00:00', after: ' 0.250'), "\n"), 0.25],
    "Apache's %{ms}T" => [DurationUnitEnum::Milliseconds, rtrim(combinedLogLine('2026-11-05 10:00:00', after: ' 250'), "\n"), 0.25],
    "Apache's %D" => [DurationUnitEnum::Microseconds, rtrim(combinedLogLine('2026-11-05 10:00:00', after: ' 250000'), "\n"), 0.25],
    'after common' => [DurationUnitEnum::Seconds, '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "GET / HTTP/1.1" 200 5120 2', 2.0],
]);

it('gives a request no duration when its last field after the size is no number', function (string $line): void {
    expect(logFormatRecords(new CombinedFormat(DurationUnitEnum::Seconds), [$line])[0][1]->duration)->toBeNull();
})->with([
    'no field after the size' => '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "GET / HTTP/1.1" 200 5120',
    'the user agent last' => rtrim(combinedLogLine('2026-11-05 10:00:00'), "\n"),
    'a dash' => rtrim(combinedLogLine('2026-11-05 10:00:00', after: ' -'), "\n"),
    'a number with its unit' => rtrim(combinedLogLine('2026-11-05 10:00:00', after: ' 12ms'), "\n"),
]);

it('gives no request a duration while the source names no unit', function (): void {
    expect(logFormatRecords(new CombinedFormat, [rtrim(combinedLogLine('2026-11-05 10:00:00', after: ' 0.250'), "\n")])[0][1]->duration)->toBeNull();
});

it('reads no request from a line that does not start as combined does', function (string $line): void {
    expect(new CombinedFormat()->time($line))->toBeNull()
        ->and(logFormatRecords(new CombinedFormat, [$line]))->toBeEmpty();
})->with([
    'a request line of -, as on a timeout' => '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "-" 408 0 "-" "-"',
    'the bytes of TLS on a plain port' => '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "\x16\x03\x01\x02\x00\x01\x00\x01\xFC\x03\x03" 400 157 "-" "-"',
    'a request line without a protocol' => '203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "GET /" 400 0 "-" "-"',
    'a time that is no date' => '203.0.113.7 - - [05/Foo/2026:10:00:00 +0000] "GET / HTTP/1.1" 200 5120 "-" "-"',
    "Apache's vhost_combined" => 'example.com:443 203.0.113.7 - - [05/Nov/2026:10:00:00 +0000] "GET / HTTP/1.1" 200 5120 "-" "-"',
    'an error of nginx' => '2026/11/05 10:00:00 [error] 1234#1234: *1 open() "/var/www/public/favicon.ico" failed (2: No such file or directory)',
]);

it('counts the other lines towards the request above them, and skips those above the first', function (): void {
    $error = '2026/11/05 09:59:00 [notice] 1234#1234: signal process started';
    $old = rtrim(combinedLogLine('2026-11-05 10:00:00'), "\n");
    $timeout = '203.0.113.7 - - [05/Nov/2026:10:30:00 +0000] "-" 408 0 "-" "-"';
    $new = rtrim(combinedLogLine('2026-11-05 11:00:00', status: 500), "\n");
    $oldStart = strlen($error) + 1;
    $newStart = $oldStart + strlen($old.$timeout) + 2;

    expect(logFormatRecords(new CombinedFormat, [$error, $old, $timeout, $new]))->toEqual([
        [[$newStart, $newStart + strlen($new) + 1], new HandledRequestDto('2026-11-05', '11:00:00', 'GET', '/', 500, null, 5_120)],
        [[$oldStart, $newStart], new HandledRequestDto('2026-11-05', '10:00:00', 'GET', '/', 200, null, 5_120)],
    ]);
});
