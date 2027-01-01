<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\LogEntriesTool;
use Fkrzski\LaravelMcpOps\Services\Logs\LogEntryService;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogCursor;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;

mutates(LogEntriesTool::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00'));
    $this->logDirectory = logDirectory();

    // An access log comes first, so the tool has to pick the first log it reads.
    config(['mcp-ops.sources' => [
        'server' => ['format' => 'caddy', 'path' => $this->logDirectory.'/server.log'],
        'app' => ['format' => 'monolog', 'path' => $this->logDirectory.'/laravel.log', 'rotation' => 'daily'],
        'worker' => ['format' => 'console', 'path' => $this->logDirectory.'/worker.log', 'backups' => 2],
    ]]);

    writeLogFile($this->logDirectory, 'laravel-2026-11-04.log', [monologLogRecord('2026-11-04 09:00:00', 'ERROR', 'Mail to jane@example.com bounced')]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 10:00:00', 'WARNING', 'Slow query'),
        monologLogRecord('2026-11-05 11:00:00', 'ERROR', 'GET https://api.example.com/users?token=SECRET123 timed out'),
    ]);
    writeLogFile($this->logDirectory, 'worker.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s FAIL\n"]);
    writeLogFile($this->logDirectory, 'server.log', [caddyLogLine('2026-11-05 10:00:00', uri: '/users?token=SECRET456')]);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

it('reads today of the first source that is no access log by default, masked', function (): void {
    OpsServer::tool(LogEntriesTool::class)
        ->assertOk()
        ->assertSee([
            '{"meta":{"source":"app","from":"2026-11-05","until":"2026-11-05","oldestDay":"2026-11-04","masks":["secrets","emails","ip_addresses","user_ids","sql_values","call_arguments"],"customMasks":0}',
            'token=[secret]',
            'Slow query',
            '"nextCursor":null',
            'A page holds at most 20 entries',
        ])
        ->assertDontSee(['SECRET123', 'bounced']);
});

it('reads the source, days, level, phrase and limit asked for', function (string $see, string $dontSee, ?string $source = null, ?string $from = null, ?string $until = null, ?string $level = null, ?string $phrase = null, ?int $limit = null): void {
    $arguments = array_filter(['source' => $source, 'from' => $from, 'until' => $until, 'level' => $level, 'phrase' => $phrase, 'limit' => $limit], static fn (string|int|null $value): bool => $value !== null);

    OpsServer::tool(LogEntriesTool::class, $arguments)
        ->assertOk()
        ->assertSee($see)
        ->assertDontSee($dontSee);
})->with([
    'a console source' => ['see' => '{"time":"2026-11-05 10:00:00","level":null,"text":"2026-11-05 10:00:00 App\\\\Jobs\\\\SendMailJob … 1s FAIL"}', 'dontSee' => 'Slow query', 'source' => 'worker'],
    'a longer period' => ['see' => 'Mail to [email] bounced', 'dontSee' => '"from":"2026-11-05"', 'from' => '2026-11-04'],
    'a part of a day' => ['see' => '"from":"2026-11-05 10:30:00","until":"2026-11-05 11:00:59"', 'dontSee' => 'Slow query', 'from' => '2026-11-05 10:30', 'until' => '2026-11-05 11:00'],
    'an earlier day' => ['see' => '"from":"2026-11-04","until":"2026-11-04"', 'dontSee' => 'Slow query', 'from' => '2026-11-04', 'until' => '2026-11-04'],
    'a level' => ['see' => '"level":"error"', 'dontSee' => 'Slow query', 'level' => 'error'],
    'a phrase' => ['see' => 'Slow query', 'dontSee' => 'timed out', 'phrase' => 'slow'],
    'a limit' => ['see' => 'at most 1 entries', 'dontSee' => '"nextCursor":null', 'limit' => 1],
]);

it('reads on from a cursor', function (): void {
    $cursor = new LogCursor((int) fileinode($this->logDirectory.'/laravel-2026-11-05.log'), strlen(monologLogRecord('2026-11-05 10:00:00', 'WARNING', 'Slow query')))->token();

    OpsServer::tool(LogEntriesTool::class, ['cursor' => $cursor])
        ->assertOk()
        ->assertSee('Slow query')
        ->assertDontSee('timed out');
});

it('pages through a period that has a time', function (): void {
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', array_map(static fn (string $time): string => monologLogRecord('2026-11-05 '.$time, 'ERROR', 'Mail timed out'), ['09:00:00', '10:00:00', '10:30:00', '11:00:59', '11:01:00']));
    $arguments = ['from' => '2026-11-05 10:00', 'until' => '2026-11-05 11:00', 'limit' => 1];
    $times = [];

    do {
        /** @var string $text */
        $text = app(LogEntriesTool::class)->handle(new Request($arguments), app(LogEntryService::class))->content()->toArray()['text'];

        /** @var array{entries: list<array{time: string}>, nextCursor: string|null} $page */
        $page = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        $times = [...$times, ...array_column($page['entries'], 'time')];
        $arguments['cursor'] = $page['nextCursor'];
    } while ($page['nextCursor'] !== null);

    expect($times)->toBe(['2026-11-05 11:00:59', '2026-11-05 10:30:00', '2026-11-05 10:00:00']);
});

it('refuses what it cannot read', function (string $error, ?string $source = null, ?string $from = null, ?string $until = null, ?string $level = null, string|int|null $phrase = null, ?int $limit = null, string|int|null $cursor = null): void {
    $arguments = array_filter(['source' => $source, 'from' => $from, 'until' => $until, 'level' => $level, 'phrase' => $phrase, 'limit' => $limit, 'cursor' => $cursor], static fn (string|int|null $value): bool => $value !== null);

    OpsServer::tool(LogEntriesTool::class, $arguments)->assertHasErrors([$error]);
})->with([
    'a cursor of no file of the source' => ['error' => 'The cursor points at a file outside this source and these days, or one rotated away since.', 'cursor' => new LogCursor(1, 0)->token()],
    'a malformed cursor' => ['error' => 'The cursor is not a nextCursor of this tool.', 'cursor' => 'nope'],
    'a level for console lines' => ['error' => 'worker lines carry no level.', 'source' => 'worker', 'level' => 'error'],
    'a period that ends before it starts' => ['error' => 'The period cannot start after it ends.', 'from' => '2026-11-05', 'until' => '2026-11-04'],
    'a time to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-11-05 12:00:01'],
    'a time in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '2026-11-05T09:00:00Z'],
    'a day to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-11-06'],
    'a first day to come' => ['error' => 'The from field must be a date before or equal to now.', 'from' => '2026-11-06'],
    'a day in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '05.11.2026'],
    'an unknown level' => ['error' => 'The selected level is invalid.', 'level' => 'fatal'],
    'a phrase of one letter' => ['error' => 'The phrase field must be at least 2 characters.', 'phrase' => 'x'],
    'a phrase too long' => ['error' => 'The phrase field must not be greater than 200 characters.', 'phrase' => str_repeat('x', 201)],
    'a phrase that is no text' => ['error' => 'The phrase field must be a string.', 'phrase' => 42],
    'a limit over the configured most' => ['error' => 'The limit field must not be greater than 50.', 'limit' => 51],
    'no entries' => ['error' => 'The limit field must be at least 1.', 'limit' => 0],
    'a cursor too long' => ['error' => 'The cursor field must not be greater than 1000 characters.', 'cursor' => str_repeat('x', 1_001)],
    'a cursor that is no text' => ['error' => 'The cursor field must be a string.', 'cursor' => 42],
]);

it('says which config key to check for a source without a file', function (): void {
    File::delete($this->logDirectory.'/worker.log');

    OpsServer::tool(LogEntriesTool::class, ['source' => 'worker'])
        ->assertHasErrors(['No log file of worker exists yet. Check mcp-ops.sources.worker.path.']);
});

it('takes the limits from the config', function (): void {
    config(['mcp-ops.limits.default_entries' => 1, 'mcp-ops.limits.max_entries' => 3]);

    OpsServer::tool(LogEntriesTool::class)->assertSee('at most 1 entries');
    OpsServer::tool(LogEntriesTool::class, ['limit' => 4])->assertHasErrors(['The limit field must not be greater than 3.']);
});

it('shows the tool only to a user with the configured ability', function (int $id, bool $allowed): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    $server = OpsServer::actingAs(new GenericUser(['id' => $id]));

    if ($allowed) {
        $server->tools()->assertRegistered(LogEntriesTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(LogEntriesTool::class)->assertOk();
    } else {
        $server->tools()->assertNotRegistered(LogEntriesTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(LogEntriesTool::class)->assertNotRegistered();
    }
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('hides the tool from every user once switched off', function (): void {
    config(['mcp-ops.tools.log-entries' => false]);

    OpsServer::tools()->assertNotRegistered(LogEntriesTool::class);
    OpsServer::tool(LogEntriesTool::class)->assertNotRegistered();
});

it('reads only the sources in its formats and hides itself without one', function (): void {
    OpsServer::tool(LogEntriesTool::class, ['source' => 'server'])->assertHasErrors(['The selected source is invalid.']);

    config(['mcp-ops.sources' => ['server' => ['format' => 'caddy', 'path' => $this->logDirectory.'/server.log']]]);

    OpsServer::tools()->assertNotRegistered(LogEntriesTool::class);
    OpsServer::tool(LogEntriesTool::class)->assertNotRegistered();
});

it('hides the tool from a guest once an ability is set', function (): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => true);

    OpsServer::tools()->assertNotRegistered(LogEntriesTool::class);
});

it('describes its parameters from the config', function (): void {
    config(['mcp-ops.limits.default_entries' => 15, 'mcp-ops.limits.max_entries' => 40, 'mcp-ops.limits.page_characters' => 30_000, 'mcp-ops.limits.scan_bytes' => 1024 ** 3]);

    $schema = app(LogEntriesTool::class)->toArray();

    expect(data_get($schema, 'inputSchema.properties.source'))->toEqual(['type' => 'string', 'description' => 'Which log to read.', 'enum' => ['app', 'worker'], 'default' => 'app'])
        ->and(data_get($schema, 'inputSchema.properties.level.description'))->toBe('Lowest level to return, e.g. error also returns critical, alert and emergency. Only for the logs with levels: app.')
        ->and(data_get($schema, 'inputSchema.properties.level.enum'))->toBe(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])
        ->and(data_get($schema, 'inputSchema.properties.limit'))->toEqual(['type' => 'integer', 'description' => 'Most entries on one page. A page also ends early at about 30,000 characters, or after reading 1024 MB of log.', 'default' => 15, 'minimum' => 1, 'maximum' => 40]);
});

it('describes itself without naming any application', function (): void {
    expect(app(LogEntriesTool::class)->toArray())->toMatchSnapshot();
});
