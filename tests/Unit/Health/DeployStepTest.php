<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Exceptions\Health\InvalidDeployStepException;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\DeployStep;

mutates(DeployStep::class);

it('reads a step with every key', function (): void {
    $step = DeployStep::fromConfig('operations', [
        'table' => 'operations',
        'column' => 'operation',
        'paths' => ['/app/operations', '/app/modules/shop/operations'],
        'connection' => 'pgsql',
        'nested' => true,
        'exclude' => ['drafts/', 'old'],
        'load' => true,
    ]);

    expect($step)->toEqual(new DeployStep('operations', 'operations', 'operation', ['/app/operations', '/app/modules/shop/operations'], 'pgsql', nested: true, exclude: ['drafts/', 'old'], load: true));
});

it('reads a flat step on the default connection that loads no file without the optional keys', function (): void {
    $step = DeployStep::fromConfig('scripts', ['table' => 'scripts', 'column' => 'name', 'paths' => ['/app/scripts']]);

    expect($step)->toHaveProperties(['connection' => null, 'nested' => false, 'exclude' => [], 'load' => false]);
});

it('looks for migrations as Laravel records them', function (): void {
    expect(DeployStep::migrations('/app/database/migrations'))->toEqual(DeployStep::fromConfig('migrations', ['table' => 'migrations', 'column' => 'migration', 'paths' => ['/app/database/migrations'], 'load' => true]));
});

it('takes null as no connection, as env() reads a missing variable', function (): void {
    expect(DeployStep::fromConfig('scripts', ['table' => 'scripts', 'column' => 'name', 'paths' => ['/app/scripts'], 'connection' => null])->connection)->toBeNull();
});

it('refuses a step it cannot read, naming the key', function (mixed $config, string $message): void {
    expect(static fn (): DeployStep => DeployStep::fromConfig('scripts', $config))
        ->toThrow(InvalidDeployStepException::class, 'mcp-ops.health.deploy_steps.scripts'.$message);
})->with(function (): iterable {
    $valid = ['table' => 'scripts', 'column' => 'name', 'paths' => ['/app/scripts']];

    yield 'no array' => ['scripts', ' must be an array with a table, a column and paths.'];
    yield 'no table' => [array_diff_key($valid, ['table' => true]), '.table must be the table that records the files that ran.'];
    yield 'an empty table' => [['table' => ''] + $valid, '.table must be'];
    yield 'no column' => [array_diff_key($valid, ['column' => true]), '.column must be the column of the table that holds their names.'];
    yield 'an empty column' => [['column' => ''] + $valid, '.column must be'];
    yield 'no paths' => [array_diff_key($valid, ['paths' => true]), '.paths must be a list of at least one directory.'];
    yield 'an empty list of paths' => [['paths' => []] + $valid, '.paths must be'];
    yield 'a path alone' => [['paths' => '/app/scripts'] + $valid, '.paths must be'];
    yield 'an empty path' => [['paths' => ['/app/scripts', '']] + $valid, '.paths must be'];
    yield 'a path that is no string' => [['paths' => [null]] + $valid, '.paths must be'];
    yield 'an empty connection' => [['connection' => ''] + $valid, '.connection must be a connection of database.connections or left out.'];
    yield 'a connection that is no string' => [['connection' => 1] + $valid, '.connection must be'];
    yield 'nested that is no boolean' => [['nested' => 'yes'] + $valid, '.nested must be true, false or left out.'];
    yield 'an exclude alone' => [['exclude' => 'drafts/'] + $valid, '.exclude must be a list of parts of paths or left out.'];
    yield 'an empty exclude, which every path contains' => [['exclude' => ['']] + $valid, '.exclude must be'];
    yield 'load that is no boolean' => [['load' => 1] + $valid, '.load must be true, false or left out.'];
});
