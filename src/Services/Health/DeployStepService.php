<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Health;

use Fkrzski\LaravelMcpOps\Dto\Health\DeployStepHealthDto;
use Fkrzski\LaravelMcpOps\ValueObjects\Health\DeployStep;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Tells which files of a deploy step the table of the step does not record.
 */
final class DeployStepService
{
    public const int MAX_NAMES = 20;

    /**
     * What each file returned. A file is loaded once per process, as an Octane worker answers many calls.
     *
     * @var array<string, object>
     */
    private static array $loaded = [];

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Filesystem $files,
    ) {}

    public function read(DeployStep $step): DeployStepHealthDto
    {
        try {
            $missing = array_diff_key($this->files($step), $this->recorded($step));
        } catch (Throwable $throwable) {
            return new DeployStepHealthDto($step->name, null, null, null, null, $throwable::class);
        }

        $pending = [];
        $skipped = 0;
        $everyRun = 0;

        foreach ($missing as $name => $file) {
            if ($step->load && $this->declines($file, 'shouldOnce')) {
                $everyRun++;
            } elseif ($step->load && $pending === [] && $this->declines($file, 'shouldRun')) {
                // Asked only before the first pending file, as what that one does can change the answer.
                $skipped++;
            } else {
                $pending[] = (string) $name;
            }
        }

        return new DeployStepHealthDto($step->name, count($pending), array_slice($pending, 0, self::MAX_NAMES), $skipped, $everyRun, error: null);
    }

    /**
     * The files of the step by the names its table records them with, sorted by them.
     *
     * @return array<array-key, string>
     */
    private function files(DeployStep $step): array
    {
        $files = [];

        foreach ($step->paths as $path) {
            foreach ($step->nested ? $this->nestedFiles($path) : $this->directFiles($path) as $relativePath => $file) {
                if (! Str::contains($relativePath, $step->exclude)) {
                    $files[substr($relativePath, 0, -strlen('.php'))] = $file;
                }
            }
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * As Laravel's Migrator finds migrations.
     *
     * @return array<string, string>
     */
    private function directFiles(string $path): array
    {
        $files = [];

        foreach (glob($path.'/*_*.php') ?: [] as $file) {
            $files[basename($file)] = $file;
        }

        return $files;
    }

    /**
     * @return array<string, string>
     */
    private function nestedFiles(string $path): array
    {
        $files = [];

        if (is_dir($path)) {
            foreach (Finder::create()->files()->name('~\.php$~')->ignoreDotFiles(false)->followLinks()->in($path) as $file) {
                $files[str_replace('\\', '/', $file->getRelativePathname())] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * The names of the files that ran, as keys.
     *
     * @return array<array-key, mixed>
     */
    private function recorded(DeployStep $step): array
    {
        $connection = $this->database->connection($step->connection);

        // Before its first run a step has no table.
        if (! $connection->getSchemaBuilder()->hasTable($step->table)) {
            return [];
        }

        // A replica can be behind the deploy that just ran.
        return $connection->table($step->table)->useWritePdo()->pluck($step->column, $step->column)->all();
    }

    /**
     * Whether the file returns an object that answers the method with false. One that fails is pending, as it would fail the deploy too.
     */
    private function declines(string $file, string $method): bool
    {
        try {
            $object = $this->load($file);

            return method_exists($object, $method) && $object->{$method}() === false;
        } catch (Throwable) {
            return false;
        }
    }

    private function load(string $file): object
    {
        if (! array_key_exists($file, self::$loaded)) {
            // Stays when the file returns no object or throws, so no later call loads it again.
            self::$loaded[$file] = new stdClass;
            // A second require of a file that declares a named class is a fatal error, whoever loaded it first.
            $returned = $this->files->requireOnce($file);

            if (is_object($returned)) {
                self::$loaded[$file] = $returned;
            }
        }

        return self::$loaded[$file];
    }
}
