<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Logs;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Contracts\Logs\LogFormat;
use Fkrzski\LaravelMcpOps\Enums\Logs\DurationUnitEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogRotationEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;

/**
 * One log from mcp-ops.sources: its files all sit next to path, and each of them but path may be gzipped.
 *
 * @template-covariant TFormat of LogFormatEnum = LogFormatEnum
 */
final readonly class LogSource
{
    /** Such as laravel-2026-12-10.log. */
    private const string DAILY_FILE = '~^(?<name>%1$s-(?<time>\d{4}-\d{2}-\d{2})%2$s)(?:\.gz)?$~';

    /** Such as access-2026-12-10T21-13-45.123-size_1.log, or without the reason before Caddy 2.11.1. */
    private const string CADDY_ROLL = '~^(?<name>%1$s-(?<time>\d{4}-\d{2}-\d{2}T\d{2}-\d{2}-\d{2}(?:\.\d{3})?)(?:-[a-z]+(?:_\d+)?)?%2$s)(?:\.gz)?$~';

    /**
     * @param  TFormat  $format
     * @param  int  $backups  Without a rotation, the rotated copies path.1 to path.N read after path.
     * @param  DurationUnitEnum|null  $durationUnit  In the combined format, the unit of the time the server took that ends each line; null when the lines hold none.
     */
    public function __construct(
        public string $name,
        public LogFormatEnum $format,
        public string $path,
        public ?LogRotationEnum $rotation = null,
        public int $backups = 0,
        public ?DurationUnitEnum $durationUnit = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws InvalidLogConfigException
     */
    public static function fromConfig(string $name, array $config): self
    {
        $key = 'mcp-ops.sources.'.$name;
        $format = is_string($config['format'] ?? null) ? LogFormatEnum::fromConfig($config['format']) : null;
        $path = $config['path'] ?? null;
        $rotation = is_string($config['rotation'] ?? null) ? LogRotationEnum::tryFrom($config['rotation']) : null;
        $backups = $config['backups'] ?? 0;
        $durationUnit = is_string($config['duration_unit'] ?? null) ? DurationUnitEnum::tryFrom($config['duration_unit']) : null;

        if (! $format instanceof LogFormatEnum) {
            throw new InvalidLogConfigException($key.'.format must be monolog, console, caddy or combined.');
        }

        if (! is_string($path) || $path === '') {
            throw new InvalidLogConfigException($key.'.path must be the full path of a log file.');
        }

        if (! $rotation instanceof LogRotationEnum && ($config['rotation'] ?? null) !== null) {
            throw new InvalidLogConfigException($key.'.rotation must be daily, caddy or left out.');
        }

        if ($rotation === LogRotationEnum::Caddy && $format !== LogFormatEnum::Caddy) {
            throw new InvalidLogConfigException($key.'.rotation can be caddy only in the caddy format.');
        }

        if (! is_int($backups) || $backups < 0) {
            throw new InvalidLogConfigException($key.'.backups must be a whole number from 0 up.');
        }

        if (! $durationUnit instanceof DurationUnitEnum && ($config['duration_unit'] ?? null) !== null) {
            throw new InvalidLogConfigException($key.'.duration_unit must be s, ms, us or left out.');
        }

        if ($durationUnit instanceof DurationUnitEnum && $format !== LogFormatEnum::Combined) {
            throw new InvalidLogConfigException($key.'.duration_unit can be set only in the combined format.');
        }

        return new self($name, $format, $path, $rotation, $backups, $durationUnit);
    }

    /**
     * @template TExpected of LogFormatEnum
     *
     * @param  TExpected  ...$formats
     *
     * @phpstan-assert-if-true self<TExpected> $this
     */
    public function isInFormat(LogFormatEnum ...$formats): bool
    {
        return in_array($this->format, $formats, true);
    }

    public function logFormat(): LogFormat
    {
        return $this->format->implementation($this->durationUnit);
    }

    /**
     * Newest first, the files of the period that exist.
     *
     * @param  CarbonImmutable  $from  The start of a day.
     * @param  CarbonImmutable  $until  The start of a day.
     * @return list<string>
     */
    public function periodFiles(CarbonImmutable $from, CarbonImmutable $until): array
    {
        return match ($this->rotation) {
            LogRotationEnum::Daily => $this->dailyFiles($from->toDateString(), $until->toDateString()),
            // A roll is named in UTC or the time of the server, at most a day off the days of the app.
            LogRotationEnum::Caddy => [...$this->currentFile(), ...$this->rolls($from->subDay()->toDateString(), $until->addDay()->toDateString())],
            null => $this->rotatedFiles(),
        };
    }

    /**
     * The file with the oldest entries, or null while the source has no file at all.
     */
    public function oldestFile(): ?string
    {
        return array_last($this->existingFiles());
    }

    /**
     * Newest first, the files the source holds now.
     *
     * @return list<string>
     */
    public function existingFiles(): array
    {
        return match ($this->rotation) {
            LogRotationEnum::Daily => array_column($this->datedFiles(self::DAILY_FILE), 'file'),
            LogRotationEnum::Caddy => [...$this->currentFile(), ...array_column($this->datedFiles(self::CADDY_ROLL), 'file')],
            null => $this->rotatedFiles(),
        };
    }

    public function filePath(string $name): string
    {
        return dirname($this->path).DIRECTORY_SEPARATOR.$name;
    }

    /**
     * @return list<string>
     */
    private function currentFile(): array
    {
        return is_file($this->path) ? [basename($this->path)] : [];
    }

    /**
     * @return list<string>
     */
    private function rotatedFiles(): array
    {
        $files = $this->currentFile();

        for ($backup = 1; $backup <= $this->backups; $backup++) {
            $file = basename($this->path).'.'.$backup;

            // Both exist while it is being gzipped, and only it is whole then.
            if (is_file($this->filePath($file))) {
                $files[] = $file;
            } elseif (is_file($this->filePath($file.'.gz'))) {
                $files[] = $file.'.gz';
            }
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private function dailyFiles(string $fromDay, string $untilDay): array
    {
        return array_column(array_filter(
            $this->datedFiles(self::DAILY_FILE),
            static fn (array $file): bool => $file['day'] >= $fromDay && $file['day'] <= $untilDay,
        ), 'file');
    }

    /**
     * @return list<string>
     */
    private function rolls(string $firstDay, string $lastDay): array
    {
        $rolls = $this->datedFiles(self::CADDY_ROLL);
        $files = [];

        foreach ($rolls as $index => $roll) {
            // A roll holds what was logged since the roll before it.
            $startDay = $rolls[$index + 1]['day'] ?? $firstDay;

            if ($roll['day'] >= $firstDay && $startDay <= $lastDay) {
                $files[] = $roll['file'];
            }
        }

        return $files;
    }

    /**
     * @return list<array{file: string, day: string}>
     */
    private function datedFiles(string $pattern): array
    {
        $file = pathinfo($this->path);
        $pattern = sprintf($pattern, preg_quote($file['filename'], '~'), isset($file['extension']) ? preg_quote('.'.$file['extension'], '~') : '');
        $files = [];

        // glob() sorts a file before its .gz, so ??= keeps the file.
        foreach (glob($this->filePath('*')) ?: [] as $path) {
            if (preg_match($pattern, basename($path), $match) === 1) {
                $files[$match['name']] ??= ['file' => basename($path), 'day' => substr($match['time'], 0, 10)];
            }
        }

        // Puts _10 after _2.
        krsort($files, SORT_NATURAL);

        return array_values($files);
    }
}
