<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Enums\Logs\DurationUnitEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogRotationEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;
use Fkrzski\LaravelMcpOps\Support\Logs\CaddyFormat;
use Fkrzski\LaravelMcpOps\Support\Logs\CombinedFormat;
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
    'rotated daily' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'rotation' => 'daily'], new LogSource('app', LogFormatEnum::Monolog, '/var/log/app.log', LogRotationEnum::Daily)],
    'rolled by Caddy' => [['format' => 'caddy', 'path' => '/var/log/caddy.log', 'rotation' => 'caddy'], new LogSource('app', LogFormatEnum::Caddy, '/var/log/caddy.log', LogRotationEnum::Caddy)],
    'with backups' => [['format' => 'console', 'path' => '/var/log/app.log', 'backups' => 3], new LogSource('app', LogFormatEnum::Console, '/var/log/app.log', backups: 3)],
    'a single file' => [['format' => 'console', 'path' => '/var/log/app.log', 'rotation' => null], new LogSource('app', LogFormatEnum::Console, '/var/log/app.log')],
    'an access log' => [['format' => 'caddy', 'path' => '/var/log/server.log', 'backups' => 5], new LogSource('app', LogFormatEnum::Caddy, '/var/log/server.log', backups: 5)],
    'caddy by its name of 0.1' => [['format' => 'access', 'path' => '/var/log/caddy.log', 'rotation' => 'caddy'], new LogSource('app', LogFormatEnum::Caddy, '/var/log/caddy.log', LogRotationEnum::Caddy)],
    'combined with the unit of its durations' => [['format' => 'combined', 'path' => '/var/log/nginx/access.log', 'backups' => 14, 'duration_unit' => 'ms'], new LogSource('app', LogFormatEnum::Combined, '/var/log/nginx/access.log', backups: 14, durationUnit: DurationUnitEnum::Milliseconds)],
    'combined without durations' => [['format' => 'combined', 'path' => '/var/log/nginx/access.log', 'duration_unit' => null], new LogSource('app', LogFormatEnum::Combined, '/var/log/nginx/access.log')],
]);

it('says which config key is wrong', function (array $config, string $message): void {
    expect(static fn (): LogSource => LogSource::fromConfig('app', $config))->toThrow(InvalidLogConfigException::class, $message);
})->with([
    'no format' => [['path' => '/var/log/app.log'], 'mcp-ops.sources.app.format must be monolog, console, caddy or combined.'],
    'an unknown format' => [['format' => 'json', 'path' => '/var/log/app.log'], 'mcp-ops.sources.app.format must be monolog, console, caddy or combined.'],
    'a format that is not text' => [['format' => 1, 'path' => '/var/log/app.log'], 'mcp-ops.sources.app.format must be monolog, console, caddy or combined.'],
    'no path' => [['format' => 'monolog'], 'mcp-ops.sources.app.path must be the full path of a log file.'],
    'an empty path' => [['format' => 'monolog', 'path' => ''], 'mcp-ops.sources.app.path must be the full path of a log file.'],
    'an unknown rotation' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'rotation' => 'weekly'], 'mcp-ops.sources.app.rotation must be daily, caddy or left out.'],
    'a rotation that is not text' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'rotation' => true], 'mcp-ops.sources.app.rotation must be daily, caddy or left out.'],
    'the rolls of Caddy in another format' => [['format' => 'console', 'path' => '/var/log/caddy.log', 'rotation' => 'caddy'], 'mcp-ops.sources.app.rotation can be caddy only in the caddy format.'],
    'the rolls of Caddy in the combined format' => [['format' => 'combined', 'path' => '/var/log/access.log', 'rotation' => 'caddy'], 'mcp-ops.sources.app.rotation can be caddy only in the caddy format.'],
    'negative backups' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'backups' => -1], 'mcp-ops.sources.app.backups must be a whole number from 0 up.'],
    'backups that are not a number' => [['format' => 'monolog', 'path' => '/var/log/app.log', 'backups' => '5'], 'mcp-ops.sources.app.backups must be a whole number from 0 up.'],
    'an unknown duration unit' => [['format' => 'combined', 'path' => '/var/log/access.log', 'duration_unit' => 'min'], 'mcp-ops.sources.app.duration_unit must be s, ms, us or left out.'],
    'a duration unit that is not text' => [['format' => 'combined', 'path' => '/var/log/access.log', 'duration_unit' => 1_000], 'mcp-ops.sources.app.duration_unit must be s, ms, us or left out.'],
    'a duration unit in another format' => [['format' => 'caddy', 'path' => '/var/log/caddy.log', 'duration_unit' => 's'], 'mcp-ops.sources.app.duration_unit can be set only in the combined format.'],
]);

it('lists the days of the period a daily log holds, newest first, each as it is or gzipped', function (string $name, string $extension): void {
    foreach ([['', ''], ['-2026-11-02', ''], ['-2026-11-03', '.gz'], ['-2026-11-04', ''], ['-2026-11-04', '.gz'], ['-2026-11-05', ''], ['-2026-11-06', '']] as [$day, $gzip]) {
        File::put($this->logDirectory.'/'.$name.$day.$extension.$gzip, '');
    }

    File::put($this->logDirectory.'/other-2026-11-04'.$extension, '');
    $source = new LogSource('app', LogFormatEnum::Monolog, $this->logDirectory.'/'.$name.$extension, LogRotationEnum::Daily);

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

    $source = new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', backups: 4);

    expect($source->periodFiles(CarbonImmutable::parse('2026-11-05'), CarbonImmutable::parse('2026-11-05')))
        ->toBe(['horizon.log', 'horizon.log.1', 'horizon.log.2.gz', 'horizon.log.4']);
});

it('lists the file and the rolls of Caddy newest first, by the time of the roll and then the number of a roll that shares it', function (): void {
    foreach ([
        'caddy.log',
        'caddy-2026-11-03T08-00-00.000.log.gz',
        'caddy-2026-11-04T09-30-00.500-size.log',
        'caddy-2026-11-04T09-30-00.500-size_1.log',
        'caddy-2026-11-04T09-30-00.500-size_1.log.gz',
        'caddy-2026-11-04T09-30-00.500-size_2.log.gz',
        'caddy-2026-11-04T09-30-00.500-size_10.log',
        'caddy-2026-11-05T00-00-00-time.log',
        'caddy-2026-11-05T10-00-00.000-size.log.gz.tmp',
        'caddy-2026-11-05T11-00-00.000-size.log.zst',
        'caddy-2026-11-04.log',
        'caddy-access.log',
        'other-2026-11-04T09-30-00.500-size.log',
    ] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    expect(new LogSource('caddy', LogFormatEnum::Caddy, $this->logDirectory.'/caddy.log', LogRotationEnum::Caddy)->existingFiles())->toBe([
        'caddy.log',
        'caddy-2026-11-05T00-00-00-time.log',
        'caddy-2026-11-04T09-30-00.500-size_10.log',
        'caddy-2026-11-04T09-30-00.500-size_2.log.gz',
        'caddy-2026-11-04T09-30-00.500-size_1.log',
        'caddy-2026-11-04T09-30-00.500-size.log',
        'caddy-2026-11-03T08-00-00.000.log.gz',
    ]);
});

it('lists the rolls of Caddy that can hold a day of the period, give or take a day for the time of the roll', function (string $day, array $files): void {
    foreach (['caddy.log', 'caddy-2026-11-01T12-00-00.000-size.log.gz', 'caddy-2026-11-03T12-00-00.000-size.log.gz', 'caddy-2026-11-05T12-00-00.000-size.log.gz', 'caddy-2026-11-08T12-00-00.000-size.log'] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    $source = new LogSource('caddy', LogFormatEnum::Caddy, $this->logDirectory.'/caddy.log', LogRotationEnum::Caddy);

    expect($source->periodFiles(CarbonImmutable::parse($day), CarbonImmutable::parse($day)))->toBe($files);
})->with([
    'a day between two rolls' => ['2026-11-04', ['caddy.log', 'caddy-2026-11-08T12-00-00.000-size.log', 'caddy-2026-11-05T12-00-00.000-size.log.gz', 'caddy-2026-11-03T12-00-00.000-size.log.gz']],
    'a day of the oldest roll' => ['2026-11-01', ['caddy.log', 'caddy-2026-11-03T12-00-00.000-size.log.gz', 'caddy-2026-11-01T12-00-00.000-size.log.gz']],
]);

it('finds the oldest backup that exists', function (): void {
    foreach (['horizon.log', 'horizon.log.1', 'horizon.log.3', 'horizon.log.9'] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    $source = new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', backups: 5);

    expect($source->oldestFile())->toBe('horizon.log.3');
});

it('finds the oldest day of a daily log among the other files of its directory', function (): void {
    foreach (['laravel-worker.log', 'laravel-2026-11-04.log', 'laravel-2026-11-02.log', 'laravel-2026-11-02.log.gz', 'other-2026-11-01.log', 'laravel.log'] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    $source = new LogSource('laravel', LogFormatEnum::Monolog, $this->logDirectory.'/laravel.log', LogRotationEnum::Daily);

    expect($source->oldestFile())->toBe('laravel-2026-11-02.log');
});

it('finds no oldest file while the source has none', function (?LogRotationEnum $rotation): void {
    File::put($this->logDirectory.'/other.log', '');

    expect(new LogSource('app', LogFormatEnum::Caddy, $this->logDirectory.'/app.log', $rotation, backups: 2)->oldestFile())->toBeNull();
})->with([
    'daily' => [LogRotationEnum::Daily],
    'rolled by Caddy' => [LogRotationEnum::Caddy],
    'with backups' => [null],
]);

it('finds no daily file in a directory that does not exist', function (): void {
    expect(new LogSource('app', LogFormatEnum::Monolog, $this->logDirectory.'/missing/app.log', LogRotationEnum::Daily)->oldestFile())->toBeNull();
});

it('lists the files a source holds now, newest first', function (?LogRotationEnum $rotation, array $files): void {
    foreach (['horizon.log', 'horizon.log.2', 'horizon.log.3.gz', 'horizon.log.4', 'horizon-2026-11-02.log', 'horizon-2026-11-03.log.gz', 'horizon-2026-11-04.log', 'horizon-worker.log', 'other.log'] as $file) {
        File::put($this->logDirectory.'/'.$file, '');
    }

    expect(new LogSource('horizon', LogFormatEnum::Console, $this->logDirectory.'/horizon.log', $rotation, backups: 3)->existingFiles())->toBe($files);
})->with([
    'daily' => [LogRotationEnum::Daily, ['horizon-2026-11-04.log', 'horizon-2026-11-03.log.gz', 'horizon-2026-11-02.log']],
    'with backups' => [null, ['horizon.log', 'horizon.log.2', 'horizon.log.3.gz']],
]);

it('puts every file of the source next to its path', function (): void {
    expect(new LogSource('app', LogFormatEnum::Monolog, '/var/log/app/laravel.log', LogRotationEnum::Daily)->filePath('laravel-2026-11-05.log'))
        ->toBe('/var/log/app'.DIRECTORY_SEPARATOR.'laravel-2026-11-05.log');
});

it('tells whether it is in one of the formats a tool reads', function (): void {
    $source = LogSource::fromConfig('horizon', ['format' => 'console', 'path' => '/var/log/horizon.log']);

    expect($source->isInFormat(LogFormatEnum::Monolog, LogFormatEnum::Console))->toBeTrue()
        ->and($source->isInFormat(LogFormatEnum::Caddy))->toBeFalse();
});

it('tells which formats carry a level', function (LogFormatEnum $format, bool $hasLevels): void {
    expect($format->hasLevels())->toBe($hasLevels);
})->with([
    'monolog' => [LogFormatEnum::Monolog, true],
    'console' => [LogFormatEnum::Console, false],
    'caddy' => [LogFormatEnum::Caddy, false],
    'combined' => [LogFormatEnum::Combined, false],
]);

it('reads each format through its implementation', function (LogFormatEnum $format, string $implementation): void {
    expect($format->implementation()::class)->toBe($implementation);
})->with([
    'monolog' => [LogFormatEnum::Monolog, MonologFormat::class],
    'console' => [LogFormatEnum::Console, ConsoleFormat::class],
    'caddy' => [LogFormatEnum::Caddy, CaddyFormat::class],
    'combined' => [LogFormatEnum::Combined, CombinedFormat::class],
]);

it('reads its lines in its format, with the unit of the time the server took', function (): void {
    expect(new LogSource('nginx', LogFormatEnum::Combined, '/var/log/nginx/access.log', durationUnit: DurationUnitEnum::Microseconds)->logFormat())->toEqual(new CombinedFormat(DurationUnitEnum::Microseconds));
});
