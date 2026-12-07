<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;

/**
 * @internal
 */
final class InstallCommand extends Command
{
    private const string CONFIG_FILE = 'mcp-ops.php';

    protected $signature = 'mcp-ops:install';

    protected $description = 'Publish the MCP Ops config file';

    public function handle(Application $app, Filesystem $files): int
    {
        $path = $app->configPath(self::CONFIG_FILE);

        if ($files->exists($path)) {
            $this->components->info('config/'.self::CONFIG_FILE.' already exists, leaving it untouched.');

            return self::SUCCESS;
        }

        $files->copy(__DIR__.'/../../config/'.self::CONFIG_FILE, $path);

        $this->components->info('Published config/'.self::CONFIG_FILE.'. Set the log sources the tools may read in it.');

        return self::SUCCESS;
    }
}
