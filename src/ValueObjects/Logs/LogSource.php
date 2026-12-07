<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Logs;

use Carbon\CarbonImmutable;
use Fkrzski\LaravelMcpOps\Enums\Logs\LogFormatEnum;
use Fkrzski\LaravelMcpOps\Exceptions\Logs\InvalidLogConfigException;

/**
 * One log from mcp-ops.sources: its files all sit next to path.
 *
 * @template-covariant TFormat of LogFormatEnum = LogFormatEnum
 */
final readonly class LogSource
{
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
     * Newest first: the days of the period with daily rotation, otherwise path and its backups whatever the days.
     *
     * @param  CarbonImmutable  $from  The start of a day.
     * @param  CarbonImmutable  $until  The start of a day.
     * @return list<string>
     */
    public function fileNames(CarbonImmutable $from, CarbonImmutable $until): array
    {
        if (! $this->daily) {
            return $this->rotatedFileNames();
        }

        $names = [];

        for ($day = $until; $day >= $from; $day = $day->subDay()) {
            $names[] = $this->dailyFileName($day->toDateString());
        }

        return $names;
    }

    /**
     * The file with the oldest entries, or null while the source has no file at all.
     */
    public function oldestFile(): ?string
    {
        return array_last($this->existingFiles());
    }

    /**
     * Newest first, the files the source holds now: every day of a daily log, otherwise path and the backups that exist.
     *
     * @return list<string>
     */
    public function existingFiles(): array
    {
        if (! $this->daily) {
            return array_values(array_filter($this->rotatedFileNames(), fn (string $name): bool => is_file($this->filePath($name))));
        }

        $pattern = str_replace('%', '\d{4}-\d{2}-\d{2}', '~^'.preg_quote($this->dailyFileName('%'), '~').'$~');
        $names = [];

        // glob() sorts by name, and the date in the name sorts the days.
        foreach (glob($this->filePath('*')) ?: [] as $path) {
            if (preg_match($pattern, basename($path)) === 1) {
                array_unshift($names, basename($path));
            }
        }

        return $names;
    }

    public function filePath(string $name): string
    {
        return dirname($this->path).DIRECTORY_SEPARATOR.$name;
    }

    /**
     * @return list<string>
     */
    private function rotatedFileNames(): array
    {
        $names = [basename($this->path)];

        for ($backup = 1; $backup <= $this->backups; $backup++) {
            $names[] = basename($this->path).'.'.$backup;
        }

        return $names;
    }

    private function dailyFileName(string $day): string
    {
        $file = pathinfo($this->path);

        return $file['filename'].'-'.$day.(isset($file['extension']) ? '.'.$file['extension'] : '');
    }
}
