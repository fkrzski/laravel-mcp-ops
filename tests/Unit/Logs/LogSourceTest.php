<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Support\Logs\AccessFormat;
use Fkrzski\LaravelMcpOps\Support\Logs\ConsoleFormat;
use Fkrzski\LaravelMcpOps\Support\Logs\MonologFormat;
use Fkrzski\LaravelMcpOps\ValueObjects\Logs\LogSource;
use Illuminate\Support\Facades\File;

mutates(LogSource::class, LogFormatEnum::class);

beforeEach(function (): void {
    $this->logDirectory = logDirectory();
});

afterEach(function (): void {
    File::deleteDirectory($this->logDirectory);
});

it('reads a source from its config', function (array $config, LogSource $source): void {
    expect(LogSource::fromConfig('app', $config))->toEqual($source);
})->with([
    'rotated daily' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'rotation' => 'daily'], new LogSource('app', LogFormatEnum::Monolog, '/var/log/app.log', daily: true, backups: 0)],
    'with backups' => [['format' => 'console', 'path' => '/var/log/app.log', 'backups' => 3], new LogSource('app', LogFormatEnum::Console, '/var/log/app.log', daily: false, backups: 3)],
    'a single file' => [['format' => 'console', 'path' => '/var/log/app.log'], new LogSource('app', LogFormatEnum::Console, '/var/log/app.log', daily: false, backups: 0)],
    'an access log' => [['format' => 'access', 'path' => '/var/log/server.log', 'backups' => 5], new LogSource('app', LogFormatEnum::Access, '/var/log/server.log', daily: false, backups: 5)],
]);

it('says which config key is wrong', function (array $config, string $message): void {
    expect(static fn (): LogSource => LogSource::fromConfig('app', $config))->toThrow(InvalidLogConfigException::class, $message);
})->with([
    'no format' => [['path' => '/var/log/app.log'], 'mcp-ops.sources.app.format must be monolog, console or access.'],
    'an unknown format' => [['format' => 'json', 'path' => '/var/log/app.log'], 'mcp-ops.sources.app.format must be monolog, console or access.'],
    'a format that is not text' => [['format' => 1, 'path' => '/var/log/app.log'], 'mcp-ops.sources.app.format must be monolog, console or access.'],
    'no path' => [['format' => 'monolog'], 'mcp-ops.sources.app.path must be the full path of a log file.'],
    'an empty path' => [['format' => 'monolog', 'path' => ''], 'mcp-ops.sources.app.path must be the full path of a log file.'],
    'an unknown rotation' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'rotation' => 'weekly'], 'mcp-ops.sources.app.rotation must be daily or left out.'],
    'negative backups' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'backups' => -1], 'mcp-ops.sources.app.backups must be a whole number from 0 up.'],
    'backups that are not a number' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'backups' => '5'], 'mcp-ops.sources.app.backups must be a whole number from 0 up.'],
]);

it('lists the days of the period a daily log holds, newest first, each as it is or gzipped', function (string $name, string $extension): void {
    foreach ([['', ''], ['-2026-11-02', ''], ['-2026-11-03', '.gz'], ['-2026-11-04', ''], ['-2026-11-04', '.gz'], ['-2026-11-05', ''], ['-2026-11-06', '']] as [$day, $gzip]) {
        File::put($this->logDirectory.'/'.$name.$day.$extension.$gzip, '');
    }

    File::put($this->logDirectory.'/other-2026-11-04'.$extension, '');
    $source = new LogSource('app', LogFormatEnum::Monolog, $this->logDirectory.'/'.$name.$extension, daily: true, backups: 0);

    expect($source->periodFiles(CarbonImmutable::parse('2026-11-03'), CarbonImmutable::parse('2026-11-05')))
        ->toBe([$name.'-2026-11-05'.$extension, $name.'-2026-11-04'.$extension, $name.'-2026-11-03'.$extension.'.gz']);
})->with([
    'with an extension' => ['laravel', '.log'],
    'without one' => ['worker', ''],
]);

it('lists the file and its backups whatever the days, each backup as it is or gzipped', function (): void {
    foreach (['horizon.log', 'horizon.log.1', 'horizon.log.1.gz', 'horizon.log.2.gz', 'horizon.log.4', 'horizon.log.5.gz'] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    $source = new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', daily: false, backups: 4);

    expect($source->periodFiles(CarbonImmutable::parse('2026-11-05'), CarbonImmutable::parse('2026-11-05')))
        ->toBe(['horizon.log', 'horizon.log.1', 'horizon.log.2.gz', 'horizon.log.4']);
});

it('finds the oldest backup that exists', function (): void {
    foreach (['horizon.log', 'horizon.log.1', 'horizon.log.3', 'horizon.log.9'] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    $source = new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', daily: false, backups: 5);

    expect($source->oldestFile())->toBe('horizon.log.3');
});

it('finds the oldest day of a daily log among the other files of its directory', function (): void {
    foreach (['laravel-worker.log', 'laravel-2026-11-04.log', 'laravel-2026-11-02.log', 'laravel-2026-11-02.log.gz', 'other-2026-11-01.log', 'laravel.log'] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    $source = new LogSource('laravel', LogFormatEnum::Monolog, $this->logDirectory.'/laravel.log', daily: true, backups: 0);

    expect($source->oldestFile())->toBe('laravel-2026-11-02.log');
});

it('finds no oldest file while the source has none', function (bool $daily): void {
    File::put($this->logDirectory.'/other.log', '');

    expect(new LogSource('app', LogFormatEnum::Monolog, $this->logDirectory.'/app.log', $daily, backups: 2)->oldestFile())->toBeNull();
})->with([
    'daily' => true,
    'with backups' => false,
]);

it('finds no daily file in a directory that does not exist', function (): void {
    expect(new LogSource('app', LogFormatEnum::Monolog, $this->logDirectory.'/missing/app.log', daily: true, backups: 0)->oldestFile())->toBeNull();
});

it('lists the files a source holds now, newest first', function (bool $daily, array $files): void {
    foreach (['horizon.log', 'horizon.log.2', 'horizon.log.3.gz', 'horizon.log.4', 'horizon-2026-11-02.log', 'horizon-2026-11-03.log.gz', 'horizon-2026-11-04.log', 'horizon-worker.log', 'other.log'] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    expect(new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', $daily, backups: 3)->existingFiles())->toBe($files);
})->with([
    'daily' => [true, ['horizon-2026-11-04.log', 'horizon-2026-11-03.log.gz', 'horizon-2026-11-02.log']],
    'with backups' => [false, ['horizon.log', 'horizon.log.2', 'horizon.log.3.gz']],
]);

it('puts every file of the source next to its path', function (): void {
    expect(new LogSource('app', LogFormatEnum::Monolog, '/var/log/app/laravel.log', daily: true, backups: 0)->filePath('laravel-2026-11-05.log'))
        ->toBe('/var/log/app'.DIRECTORY_SEPARATOR.'laravel-2026-11-05.log');
});

it('tells whether it is in one of the formats a tool reads', function (): void {
    $source = LogSource::fromConfig('horizon', ['format' => 'console', 'path' => '/var/log/horizon.log']);

    expect($source->isInFormat(LogFormatEnum::Monolog, LogFormatEnum::Console))->toBeTrue()
        ->and($source->isInFormat(LogFormatEnum::Access))->toBeFalse();
});

it('tells which formats carry a level', function (LogFormatEnum $format, bool $hasLevels): void {
    expect($format->hasLevels())->toBe($hasLevels);
})->with([
    'monolog' => [LogFormatEnum::Monolog, true],
    'console' => [LogFormatEnum::Console, false],
    'access' => [LogFormatEnum::Access, false],
]);

it('reads each format through its implementation', function (LogFormatEnum $format, string $implementation): void {
    expect($format->implementation()::class)->toBe($implementation);
})->with([
    'monolog' => [LogFormatEnum::Monolog, MonologFormat::class],
    'console' => [LogFormatEnum::Console, ConsoleFormat::class],
    'access' => [LogFormatEnum::Access, AccessFormat::class],
]);
