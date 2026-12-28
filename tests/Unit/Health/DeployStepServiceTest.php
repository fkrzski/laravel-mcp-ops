<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Dto\Health\DeployStepHealthDto;
use Fkrzski\LaravelMcpOps\Services\Health\DeployStepService;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\DeployStep;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

mutates(DeployStepService::class);

beforeEach(function (): void {
    $this->directory = logDirectory();
    useDeployDatabase();
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

/**
 * @param  list<string>|null  $paths  The directory of the test by default.
 * @param  list<string>  $exclude
 */
function readDeployStep(?array $paths = null, ?string $connection = null, bool $nested = false, array $exclude = [], bool $load = true): DeployStepHealthDto
{
    return app(DeployStepService::class)->read(new DeployStep('migrations', 'migrations', 'migration', $paths ?? [test()->directory], $connection, $nested, $exclude, $load));
}

/**
 * A file that returns an object with these methods, or none, as a migration or an operation does.
 */
function writeDeployFile(string $name, string $methods = ''): void
{
    File::ensureDirectoryExists(dirname(test()->directory.'/'.$name));
    File::put(test()->directory.'/'.$name, "<?php\n\nreturn new class { {$methods} };\n");
}

it('tells the files the table does not record, by name', function (): void {
    recordDeployFiles('migrations', 'migration', ['2026_01_01_000000_create_orders_table']);
    writeDeployFile('2026_01_01_000000_create_orders_table.php');
    writeDeployFile('2026_12_28_101500_add_region.php');
    writeDeployFile('2026_12_27_090000_add_country.php');

    expect(readDeployStep())->toEqual(new DeployStepHealthDto('migrations', pending: 2, pendingNames: ['2026_12_27_090000_add_country', '2026_12_28_101500_add_region'], skipped: 0, everyRun: 0, error: null));
});

it('tells nothing pending once every file ran', function (): void {
    recordDeployFiles('migrations', 'migration', ['2026_01_01_000000_create_orders_table', 'a_file_deleted_since']);
    writeDeployFile('2026_01_01_000000_create_orders_table.php');

    expect(readDeployStep())->toEqual(new DeployStepHealthDto('migrations', 0, [], 0, 0, error: null));
});

it('tells every file pending before the table exists', function (): void {
    writeDeployFile('2026_01_01_000000_create_orders_table.php');

    expect(readDeployStep()->pendingNames)->toBe(['2026_01_01_000000_create_orders_table']);
});

it('finds only what Laravel takes for a migration in a flat step', function (): void {
    writeDeployFile('2026_01_01_create_orders_table.php');
    writeDeployFile('helpers.php');
    writeDeployFile('2026_01_01_notes.txt');
    writeDeployFile('archive/2025_01_01_create_carts_table.php');

    expect(readDeployStep()->pendingNames)->toBe(['2026_01_01_create_orders_table']);
});

it('finds every file of a nested step by its relative path', function (): void {
    recordDeployFiles('migrations', 'migration', ['2026/12/fill_regions']);
    writeDeployFile('warmup.php');
    writeDeployFile('2026/12/fill_regions.php');
    writeDeployFile('2026/11/fill_regions.php');
    writeDeployFile('2026/11/notes.txt');
    writeDeployFile('.hidden.php');

    expect(readDeployStep(nested: true)->pendingNames)->toBe(['.hidden', '2026/11/fill_regions', 'warmup']);
});

it('writes the relative path with slashes on every system', function (): void {
    writeDeployFile('2026\\fill_regions.php');

    expect(readDeployStep(nested: true)->pendingNames)->toBe(['2026/fill_regions']);
});

it('follows a linked directory of a nested step', function (): void {
    writeDeployFile('real/shared/fill_regions.php');
    File::ensureDirectoryExists($this->directory.'/operations');
    symlink($this->directory.'/real/shared', $this->directory.'/operations/shared');

    expect(readDeployStep([$this->directory.'/operations'], nested: true)->pendingNames)->toBe(['shared/fill_regions']);
})->skipOnWindows();

it('reads the files of every path, sorted by name across them', function (): void {
    writeDeployFile('app/2026_01_02_b.php');
    writeDeployFile('module/2026_01_01_a.php');
    writeDeployFile('module/2026_01_03_c.php');

    expect(readDeployStep([$this->directory.'/app', $this->directory.'/module'])->pendingNames)->toBe(['2026_01_01_a', '2026_01_02_b', '2026_01_03_c']);
});

it('finds no file in a path that does not exist', function (bool $nested): void {
    expect(readDeployStep([$this->directory.'/missing'], nested: $nested))->toEqual(new DeployStepHealthDto('migrations', 0, [], 0, 0, error: null));
})->with(['flat' => false, 'nested' => true]);

it('matches a name that reads as a number', function (): void {
    recordDeployFiles('migrations', 'migration', ['1']);
    writeDeployFile('1.php');
    writeDeployFile('2.php');

    expect(readDeployStep(nested: true)->pendingNames)->toBe(['2']);
});

it('passes over the files whose relative path contains an excluded part', function (): void {
    writeDeployFile('drafts/fill_regions.php');
    writeDeployFile('2026/fill_regions_old.php');
    writeDeployFile('2026/fill_regions.php');

    expect(readDeployStep(nested: true, exclude: ['drafts/', '_old.php'])->pendingNames)->toBe(['2026/fill_regions']);
});

it('names the first twenty pending files and counts them all', function (): void {
    foreach (range(1, 21) as $number) {
        writeDeployFile(sprintf('2026_%02d.php', $number));
    }

    $step = readDeployStep();

    expect($step->pending)->toBe(21)
        ->and($step->pendingNames)->toHaveCount(20)
        ->and($step->pendingNames)->toContain('2026_01', '2026_20');
});

it('counts a file that runs on every deploy apart from the pending ones', function (): void {
    writeDeployFile('1_clear_cache.php', 'public function shouldOnce(): bool { return false; }');
    writeDeployFile('2_fill_regions.php', 'public function shouldOnce(): bool { return true; } public function shouldRun(): bool { return true; }');
    writeDeployFile('3_warm_cache.php', 'public function shouldOnce(): bool { return false; } public function shouldRun(): bool { return false; }');

    expect(readDeployStep())->toHaveProperties(['pending' => 1, 'pendingNames' => ['2_fill_regions'], 'skipped' => 0, 'everyRun' => 2]);
});

it('counts a file that declines to run as skipped', function (): void {
    writeDeployFile('1_add_index.php', 'public function shouldRun(): bool { return false; }');
    writeDeployFile('2_add_region.php', 'public function shouldRun(): bool { return false; }');

    expect(readDeployStep())->toHaveProperties(['pending' => 0, 'skipped' => 2, 'everyRun' => 0]);
});

it('asks no file after a pending one whether it runs, as the answer can depend on it', function (): void {
    writeDeployFile('1_add_index.php', 'public function shouldRun(): bool { return false; }');
    writeDeployFile('2_add_region.php');
    writeDeployFile('3_fill_region.php', 'public function shouldRun(): bool { return false; }');

    expect(readDeployStep())->toHaveProperties(['pendingNames' => ['2_add_region', '3_fill_region'], 'skipped' => 1]);
});

it('counts a file as pending that cannot tell', function (string $code): void {
    File::put($this->directory.'/2026_add_region.php', $code);

    expect(readDeployStep())->toHaveProperties(['pending' => 1, 'skipped' => 0, 'everyRun' => 0, 'error' => null]);
})->with([
    'a plain script' => ['<?php $ran = true;'],
    'one that throws' => ['<?php throw new RuntimeException("No region");'],
    'one that does not parse' => ['<?php return new class {'],
    'one whose method throws' => ['<?php return new class { public function shouldRun(): bool { throw new RuntimeException("No region"); } };'],
    'one whose method takes arguments' => ['<?php return new class { public function shouldRun(string $region): bool { return false; } };'],
]);

it('loads no file that ran, nor any file of a step without load', function (bool $load, string $file, int $pending): void {
    recordDeployFiles('migrations', 'migration', ['1_ran']);
    File::put($this->directory.'/'.$file, '<?php file_put_contents(__DIR__."/loads", "x", FILE_APPEND);');

    expect(readDeployStep(load: $load)->pending)->toBe($pending)
        ->and(File::exists($this->directory.'/loads'))->toBeFalse();
})->with([
    'one that ran' => [true, '1_ran.php', 0],
    'a pending one without load' => [false, '2_pending.php', 1],
]);

it('loads a file once per process and keeps asking its object', function (): void {
    File::put($this->directory.'/1_flag.php', '<?php file_put_contents(__DIR__."/loads", "x", FILE_APPEND); return new class { public function shouldRun(): bool { return is_file(__DIR__."/enabled"); } };');

    $before = readDeployStep();
    File::put($this->directory.'/enabled', '');
    $after = readDeployStep();

    expect([$before->skipped, $before->pending, $after->skipped, $after->pending])->toBe([1, 0, 0, 1])
        ->and(File::get($this->directory.'/loads'))->toBe('x');
});

it('loads a file that throws no second time', function (): void {
    File::put($this->directory.'/1_broken.php', '<?php file_put_contents(__DIR__."/loads", "x", FILE_APPEND); throw new RuntimeException("Broken");');

    readDeployStep();

    expect(readDeployStep()->pending)->toBe(1)
        ->and(File::get($this->directory.'/loads'))->toBe('x');
});

it('survives a named class the process loaded before', function (): void {
    $path = $this->directory.'/2026_01_01_create_orders_table.php';
    File::put($path, '<?php final class CreateOrdersTableOf'.getmypid().' {}');
    // As Laravel's Migrator loads it, and a second require would be a fatal error.
    File::getRequire($path);

    expect(readDeployStep())->toHaveProperties(['pending' => 1, 'error' => null]);
});

it('reads the table on the connection of the step', function (): void {
    config(['database.connections.reports' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'shop_']]);
    recordDeployFiles('migrations', 'migration', ['1_ran'], 'reports');
    writeDeployFile('1_ran.php');

    expect(readDeployStep(connection: 'reports')->pending)->toBe(0)
        ->and(readDeployStep()->pending)->toBe(1);
});

it('reads the table where the deploy writes it, not on a replica behind it', function (): void {
    recordDeployFiles('migrations', 'migration', ['1_ran']);
    writeDeployFile('1_ran.php');
    DB::enableQueryLog();

    readDeployStep();

    expect(array_last(DB::getQueryLog()))->toMatchArray(['readWriteType' => 'write']);
});

it('tells the class of the exception alone when the table cannot be read', function (string $connection, string $error): void {
    config(['database.connections.down' => ['driver' => 'sqlite', 'database' => '/secret/host/missing.sqlite']]);
    writeDeployFile('1_pending.php');

    expect(readDeployStep(connection: $connection))->toEqual(new DeployStepHealthDto('migrations', null, null, null, null, $error));
})->with([
    'a database that is down' => ['down', QueryException::class],
    'no such connection' => ['missing', InvalidArgumentException::class],
]);
