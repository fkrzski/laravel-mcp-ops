<?php

declare(strict_types=1);

dataset('package source files', function (): iterable {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../src', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            yield $file->getFilename() => [$file->getPathname()];
        }
    }
});

// Pest's toUse() skips classes it cannot autoload, and no App\ class exists here, so it never fails.
test('the package does not reach into the application', function (string $path): void {
    $names = array_map(
        static fn (array|string $token): string => is_array($token) && in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) ? ltrim($token[1], '\\') : '',
        token_get_all((string) file_get_contents($path)),
    );

    expect(array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'App\\'))))->toBeEmpty();
})->with('package source files');
