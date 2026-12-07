<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\ValueObjects\Health\MonitoredQueue;

mutates(MonitoredQueue::class);

it('reads a queue as queue:monitor does', function (string $entry, MonitoredQueue $queue): void {
    expect(MonitoredQueue::fromConfig($entry, defaultConnection: 'redis'))->toEqual($queue);
})->with([
    'with its connection' => ['sqs:reports', new MonitoredQueue('sqs', 'reports')],
    'alone, on the default connection' => ['tracking', new MonitoredQueue('redis', 'tracking')],
    'with a colon in its name' => ['database:mails:high', new MonitoredQueue('database', 'mails:high')],
]);
