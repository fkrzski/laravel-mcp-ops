<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class LogFilesDto
{
    /**
     * @param  int  $files  How many files the source holds now.
     * @param  int  $bytes  What they take together on disk.
     */
    public function __construct(
        public string $source,
        public int $files,
        public int $bytes,
    ) {}
}
