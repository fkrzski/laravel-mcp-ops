<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

/**
 * The exception a monolog record was logged with or a job failed with, as written, so its parts still need masking.
 */
final readonly class MonologExceptionDto
{
    /**
     * @param  string  $thrownAt  file:line
     * @param  list<string>  $frames  The file:line of each frame of its stack trace that names one, nearest first.
     * @param  string|null  $location  The first place outside vendor/ and the entry files, where it was thrown or in its frames, relative to the application.
     * @param  list<MonologExceptionDto>  $causes  Its previous exceptions, nearest first; a cause holds none of its own, nor does the exception of a failed job.
     */
    public function __construct(
        public string $class,
        public string $message,
        public string $thrownAt,
        public array $frames,
        public ?string $location,
        public array $causes,
    ) {}
}
