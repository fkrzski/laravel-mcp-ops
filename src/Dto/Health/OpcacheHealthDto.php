<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class OpcacheHealthDto
{
    /**
     * The numbers are null while OPcache is off, all of them when reading its status failed, and usedMemory when PHP tells it below zero.
     *
     * @param  bool|null  $enabled  Null when reading the status failed.
     * @param  bool|null  $full  No room is left for more scripts, which then run uncached.
     * @param  bool|null  $validatesTimestamps  opcache.validate_timestamps: it checks the file of a cached script for changes.
     * @param  float|null  $hitRate  A percentage.
     * @param  string|null  $error  The class of the exception reading the status failed with, such as opcache.restrict_api refusing it.
     */
    public function __construct(
        public ?bool $enabled,
        public ?bool $full,
        public ?bool $validatesTimestamps,
        public ?int $usedMemory,
        public ?int $freeMemory,
        public ?float $hitRate,
        public ?int $scripts,
        public ?string $error,
    ) {}
}
