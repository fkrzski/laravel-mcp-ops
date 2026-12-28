<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\ValueObjects\Health;

use Fkrzski\LaravelMcpOps\Exceptions\Health\InvalidDeployStepException;

/**
 * One entry of mcp-ops.health.deploy_steps: files that each run once, with the table that records the ones that ran.
 */
final readonly class DeployStep
{
    /**
     * @param  string  $column  The column of the table that holds the names of the files.
     * @param  list<string>  $paths  The directories of the files.
     * @param  string|null  $connection  The connection of the table, null for the default one.
     * @param  bool  $nested  Whether the subdirectories count too, and the table holds paths relative to the directory instead of file names.
     * @param  list<string>  $exclude  Files whose relative path contains one of these do not count.
     * @param  bool  $load  Whether a file without a row is loaded and asked its shouldOnce() and shouldRun().
     */
    public function __construct(
        public string $name,
        public string $table,
        public string $column,
        public array $paths,
        public ?string $connection = null,
        public bool $nested = false,
        public array $exclude = [],
        public bool $load = false,
    ) {}

    /**
     * The step a config without deploy steps has.
     */
    public static function migrations(string $path): self
    {
        return new self('migrations', 'migrations', 'migration', [$path], load: true);
    }

    /**
     * @throws InvalidDeployStepException
     */
    public static function fromConfig(string $name, mixed $config): self
    {
        $key = 'mcp-ops.health.deploy_steps.'.$name;

        if (! is_array($config)) {
            throw new InvalidDeployStepException($key.' must be an array with a table, a column and paths.');
        }

        $table = $config['table'] ?? null;
        $column = $config['column'] ?? null;
        $paths = self::strings($config['paths'] ?? null);
        $connection = $config['connection'] ?? null;
        $nested = $config['nested'] ?? false;
        $exclude = self::strings($config['exclude'] ?? []);
        $load = $config['load'] ?? false;

        if (! is_string($table) || $table === '') {
            throw new InvalidDeployStepException($key.'.table must be the table that records the files that ran.');
        }

        if (! is_string($column) || $column === '') {
            throw new InvalidDeployStepException($key.'.column must be the column of the table that holds their names.');
        }

        if ($paths === null || $paths === []) {
            throw new InvalidDeployStepException($key.'.paths must be a list of at least one directory.');
        }

        if ($connection !== null && (! is_string($connection) || $connection === '')) {
            throw new InvalidDeployStepException($key.'.connection must be a connection of database.connections or left out.');
        }

        if (! is_bool($nested)) {
            throw new InvalidDeployStepException($key.'.nested must be true, false or left out.');
        }

        if ($exclude === null) {
            throw new InvalidDeployStepException($key.'.exclude must be a list of parts of paths or left out.');
        }

        if (! is_bool($load)) {
            throw new InvalidDeployStepException($key.'.load must be true, false or left out.');
        }

        return new self($name, $table, $column, $paths, $connection, $nested, $exclude, $load);
    }

    /**
     * Null unless the value holds nothing but strings with text in them.
     *
     * @return list<string>|null
     */
    private static function strings(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $strings = [];

        foreach ($value as $string) {
            if (! is_string($string) || $string === '') {
                return null;
            }

            $strings[] = $string;
        }

        return $strings;
    }
}
