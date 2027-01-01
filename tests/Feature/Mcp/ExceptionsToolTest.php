<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Mcp\Servers\OpsServer;
use Fkrzski\LaravelMcpOps\Mcp\Tools\Logs\ExceptionsTool;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;

mutates(ExceptionsTool::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00'));
    $this->logDirectory = logDirectory();

    // A console log comes first, so the tool has to pick the first log with levels.
    config(['mcp-ops.sources' => [
        'worker' => ['format' => 'console', 'path' => $this->logDirectory.'/worker.log'],
        'app' => ['format' => 'monolog', 'path' => $this->logDirectory.'/laravel.log', 'rotation' => 'daily'],
        'audit' => ['format' => 'monolog', 'path' => $this->logDirectory.'/audit.log'],
    ]]);

    $thrownAt = base_path('app/Services/MailService.php').':12';

    writeLogFile($this->logDirectory, 'laravel-2026-11-04.log', [exceptionLogRecord('2026-11-04 09:00:00', 'App\Exceptions\MailException', 'Mail to jane@example.com bounced', $thrownAt)]);
    writeLogFile($this->logDirectory, 'laravel-2026-11-05.log', [
        monologLogRecord('2026-11-05 09:00:00', 'WARNING', 'Slow query'),
        exceptionLogRecord('2026-11-05 10:00:00', 'App\Exceptions\MailException', 'Mail to john@example.com bounced', $thrownAt),
        exceptionLogRecord('2026-11-05 10:30:00', 'App\Exceptions\MailException', 'GET https://api.example.com/users?token=SECRET123 timed out', $thrownAt),
        monologLogRecord('2026-11-05 11:00:00', 'ERROR', 'Cache down'),
    ]);
    writeLogFile($this->logDirectory, 'audit.log', [monologLogRecord('2026-11-05 08:00:00', 'ERROR', 'Audit trail broken')]);
    writeLogFile($this->logDirectory, 'worker.log', ["  2026-11-05 10:00:00 App\\Jobs\\SendMailJob ........ 1s FAIL\n"]);
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

it('groups the errors of today in the first log with levels, masked and relative to the application', function (): void {
    OpsServer::tool(ExceptionsTool::class)
        ->assertOk()
        ->assertSee([
            '{"meta":{"source":"app","from":"2026-11-05","until":"2026-11-05","oldestDay":"2026-11-04","masks":["secrets","emails","ip_addresses","user_ids","sql_values","call_arguments"],"customMasks":0,"incomplete":false,"readBackTo":null}',
            '"class":"App\\\\Exceptions\\\\MailException","message":"GET https://api.example.com/users?token=[secret] timed out","location":"app/Services/MailService.php:12","count":2,"perDay":{"2026-11-05":2},"perHour":{"10":2},"firstSeen":"2026-11-05 10:00:00","lastSeen":"2026-11-05 10:30:00"',
            '"class":null,"message":"Cache down","location":null,"count":1',
            '"totalGroups":2',
        ])
        ->assertDontSee(['SECRET123', 'john@example.com', 'Slow query', 'jane@example.com']);
});

/**
 * The arguments that are set, so a dataset can name only the ones it sends.
 *
 * @return array<string, string|int>
 */
function exceptionsToolArguments(?string $source = null, ?string $from = null, ?string $until = null, ?string $level = null, ?string $sort = null, ?int $limit = null): array
{
    return array_filter(['source' => $source, 'from' => $from, 'until' => $until, 'level' => $level, 'sort' => $sort, 'limit' => $limit], static fn (string|int|null $value): bool => $value !== null);
}

it('groups the source, days, level, order and number of groups asked for', function (string $see, string $dontSee, ?string $source = null, ?string $from = null, ?string $until = null, ?string $level = null, ?string $sort = null, ?int $limit = null): void {
    OpsServer::tool(ExceptionsTool::class, exceptionsToolArguments($source, $from, $until, $level, $sort, $limit))
        ->assertOk()
        ->assertSee($see)
        ->assertDontSee($dontSee);
})->with([
    'another log' => ['see' => '"message":"Audit trail broken"', 'dontSee' => 'Cache down', 'source' => 'audit'],
    'a longer period' => ['see' => '"count":3,"perDay":{"2026-11-04":1,"2026-11-05":2},"perHour":null', 'dontSee' => '"from":"2026-11-05"', 'from' => '2026-11-04'],
    'a part of a day' => ['see' => '"count":1,"perDay":{"2026-11-05":1},"perHour":{"10":1}', 'dontSee' => 'Cache down', 'from' => '2026-11-05 10:30', 'until' => '2026-11-05 10:30'],
    'an earlier day' => ['see' => '"until":"2026-11-04"', 'dontSee' => 'Cache down', 'from' => '2026-11-04', 'until' => '2026-11-04'],
    'a lower level' => ['see' => '"message":"Slow query"', 'dontSee' => '"totalGroups":2', 'level' => 'warning'],
    'the newest first' => ['see' => '"groups":[{"class":null,"message":"Cache down"', 'dontSee' => '"groups":[{"class":"App', 'sort' => 'last_seen'],
    'the most frequent first' => ['see' => '"groups":[{"class":"App', 'dontSee' => '"groups":[{"class":null', 'sort' => 'count'],
    'fewer groups' => ['see' => '"totalGroups":2', 'dontSee' => 'Cache down', 'limit' => 1],
]);

it('refuses what it cannot count', function (string $error, ?string $source = null, ?string $from = null, ?string $until = null, ?string $level = null, ?string $sort = null, ?int $limit = null): void {
    OpsServer::tool(ExceptionsTool::class, exceptionsToolArguments($source, $from, $until, $level, $sort, $limit))->assertHasErrors([$error]);
})->with([
    'a period that ends before it starts' => ['error' => 'The period cannot start after it ends.', 'from' => '2026-11-05', 'until' => '2026-11-04'],
    'a time to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-11-05 12:00:01'],
    'a time in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '2026-11-05T09:00:00Z'],
    'a day to come' => ['error' => 'The until field must be a date before or equal to now.', 'until' => '2026-11-06'],
    'a first day to come' => ['error' => 'The from field must be a date before or equal to now.', 'from' => '2026-11-06'],
    'a day in another format' => ['error' => 'The from field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'from' => '05.11.2026'],
    'a last day in another format' => ['error' => 'The until field must be a day, Y-m-d, or a time, Y-m-d H:i or Y-m-d H:i:s.', 'until' => '05.11.2026'],
    'an unknown level' => ['error' => 'The selected level is invalid.', 'level' => 'fatal'],
    'an unknown order' => ['error' => 'The selected sort is invalid.', 'sort' => 'newest'],
    'more groups than configured' => ['error' => 'The limit field must not be greater than 30.', 'limit' => 31],
    'no groups' => ['error' => 'The limit field must be at least 1.', 'limit' => 0],
]);

it('says which config key to check for a log without a file', function (): void {
    File::delete($this->logDirectory.'/audit.log');

    OpsServer::tool(ExceptionsTool::class, ['source' => 'audit'])
        ->assertHasErrors(['No log file of audit exists yet. Check mcp-ops.sources.audit.path.']);
});

it('takes the number of groups from the config', function (): void {
    config(['mcp-ops.limits.default_groups' => 1, 'mcp-ops.limits.max_groups' => 3]);

    OpsServer::tool(ExceptionsTool::class)->assertSee('"totalGroups":2')->assertDontSee('Cache down');
    OpsServer::tool(ExceptionsTool::class, ['limit' => 4])->assertHasErrors(['The limit field must not be greater than 3.']);
});

it('shows the tool only to a user with the configured ability', function (int $id, bool $allowed): void {
    config(['mcp-ops.ability' => 'read-logs']);
    Gate::define('read-logs', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 1);

    if ($allowed) {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertRegistered(ExceptionsTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(ExceptionsTool::class)->assertOk();
    } else {
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tools()->assertNotRegistered(ExceptionsTool::class);
        OpsServer::actingAs(new GenericUser(['id' => $id]))->tool(ExceptionsTool::class)->assertNotRegistered();
    }
})->with([
    'allowed' => [1, true],
    'denied' => [2, false],
]);

it('hides the tool from every user once switched off', function (): void {
    config(['mcp-ops.tools.exceptions' => false]);

    OpsServer::tools()->assertNotRegistered(ExceptionsTool::class);
    OpsServer::tool(ExceptionsTool::class)->assertNotRegistered();
});

it('reads only the sources in its formats and hides itself without one', function (): void {
    OpsServer::tool(ExceptionsTool::class, ['source' => 'worker'])->assertHasErrors(['The selected source is invalid.']);

    config(['mcp-ops.sources' => ['worker' => ['format' => 'console', 'path' => $this->logDirectory.'/worker.log']]]);

    OpsServer::tools()->assertNotRegistered(ExceptionsTool::class);
    OpsServer::tool(ExceptionsTool::class)->assertNotRegistered();
});

it('describes its parameters from the config', function (): void {
    config(['mcp-ops.limits.default_groups' => 5, 'mcp-ops.limits.max_groups' => 15, 'mcp-ops.limits.scan_bytes' => 1024 ** 3]);

    $schema = app(ExceptionsTool::class)->toArray();

    expect(data_get($schema, 'inputSchema.properties.source'))->toEqual(['type' => 'string', 'description' => 'Which log to read. Only the logs with levels hold errors.', 'enum' => ['app', 'audit'], 'default' => 'app'])
        ->and(data_get($schema, 'inputSchema.properties.level.enum'))->toBe(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])
        ->and(data_get($schema, 'inputSchema.properties.sort.enum'))->toBe(['count', 'last_seen'])
        ->and(data_get($schema, 'inputSchema.properties.limit'))->toEqual(['type' => 'integer', 'description' => 'Most groups to list; totalGroups tells how many the period holds. Counting stops after reading 1024 MB of log, and meta.incomplete then says so.', 'default' => 5, 'minimum' => 1, 'maximum' => 15]);
});

it('describes itself without naming any application', function (): void {
    expect(app(ExceptionsTool::class)->toArray())->toMatchSnapshot();
});
