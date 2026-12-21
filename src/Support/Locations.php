<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support;

use Illuminate\Support\Str;

final readonly class Locations
{
    /**
     * @param  string  $basePath  The application's directory, which locations are relative to.
     */
    public function __construct(
        private string $basePath,
    ) {}

    /**
     * The first place outside vendor/ and the entry files, with slashes, and relative to the application when it lies inside it.
     *
     * @param  list<string>  $places  file:line, the innermost first.
     */
    public function first(array $places): ?string
    {
        $basePath = strtr($this->basePath, '\\', '/').'/';

        foreach ($places as $place) {
            $place = strtr($place, '\\', '/');
            $place = str_starts_with($place, $basePath) ? substr($place, strlen($basePath)) : $place;

            if (! $this->isOutsideApplication(Str::beforeLast($place, ':'))) {
                return $place;
            }
        }

        return null;
    }

    /**
     * The entry files count as outside too: everything passes through them, which would glue unrelated places together.
     *
     * @param  string  $file  Relative to the application when it lies inside it.
     */
    private function isOutsideApplication(string $file): bool
    {
        return str_contains('/'.$file, '/vendor/') || $file === 'artisan' || str_starts_with($file, 'public/');
    }
}
