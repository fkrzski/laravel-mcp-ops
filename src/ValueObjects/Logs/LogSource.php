<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Logs;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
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

    /**
     * @param  TFormat  $format
     * @param  bool  $daily  Files named {name}-Y-m-d next to path, as Laravel's daily channel writes them.
     * @param  int  $backups  Without daily rotation, the rotated copies path.1 to path.N read after path.
     */
    public function __construct(
        public string $name,
        public LogFormatEnum $format,
        public string $path,
        public bool $daily,
        public int $backups,
    ) {}

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws InvalidLogConfigException
     */
    public static function fromConfig(string $name, array $config): self
    {
        $key = 'mcp-ops.sources.'.$name;
        $format = is_string($config['format'] ?? null) ? LogFormatEnum::tryFrom($config['format']) : null;
        $path = $config['path'] ?? null;
        $rotation = $config['rotation'] ?? null;
        $backups = $config['backups'] ?? 0;

        if (! $format instanceof LogFormatEnum) {
            throw new InvalidLogConfigException($key.'.format must be monolog, console or access.');
        }

        if (! is_string($path) || $path === '') {
            throw new InvalidLogConfigException($key.'.path must be the full path of a log file.');
        }

        if ($rotation !== null && $rotation !== 'daily') {
            throw new InvalidLogConfigException($key.'.rotation must be daily or left out.');
        }

        if (! is_int($backups) || $backups < 0) {
            throw new InvalidLogConfigException($key.'.backups must be a whole number from 0 up.');
        }

        return new self($name, $format, $path, $rotation === 'daily', $backups);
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

    /**
     * Newest first, the files of the period that exist.
     *
     * @param  CarbonImmutable  $from  The start of a day.
     * @param  CarbonImmutable  $until  The start of a day.
     * @return list<string>
     */
    public function periodFiles(CarbonImmutable $from, CarbonImmutable $until): array
    {
        return $this->daily ? $this->dailyFiles($from->toDateString(), $until->toDateString()) : $this->rotatedFiles();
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
        return $this->daily ? array_column($this->datedFiles(self::DAILY_FILE), 'file') : $this->rotatedFiles();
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

        krsort($files);

        return array_values($files);
    }
}
