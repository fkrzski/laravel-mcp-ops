<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Console\InstallCommand;
use Illuminate\Support\Facades\File;

mutates(InstallCommand::class);

/**
 * A throwaway config directory: parallel test processes boot out of the testbench skeleton.
 */
function installConfigDirectory(): string
{
    return sys_get_temp_dir().'/laravel-mcp-ops-install-'.getmypid();
}

function publishedConfig(): string
{
    return installConfigDirectory().'/mcp-ops.php';
}

beforeEach(function (): void {
    File::deleteDirectory(installConfigDirectory());
    File::ensureDirectoryExists(installConfigDirectory());

    app()->useConfigPath(installConfigDirectory());
});

afterEach(function (): void {
    File::deleteDirectory(installConfigDirectory());
});

it('publishes the config file', function (): void {
    $this->pendingCommand('mcp-ops:install')
        ->expectsOutputToContain('Published config/mcp-ops.php. Set the log sources the tools may read in it.')
        ->assertSuccessful();

    expect(File::get(publishedConfig()))
        ->toBe(File::get(__DIR__.'/../../config/mcp-ops.php'));
});

it('leaves an already published config file untouched', function (): void {
    File::put(publishedConfig(), '<?php return [];');

    $this->pendingCommand('mcp-ops:install')
        ->expectsOutputToContain('config/mcp-ops.php already exists, leaving it untouched.')
        ->doesntExpectOutputToContain('Published')
        ->assertSuccessful();

    expect(File::get(publishedConfig()))->toBe('<?php return [];');
});
