<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Health;

final readonly class HealthMetaDto
{
    /**
     * @param  string  $process  The server API of the PHP process that answered, such as fpm-fcgi or frankenphp: debug and OPcache describe that process alone.
     * @param  string  $processStartedAt  Y-m-d H:i:s in timezone: when the application booted in this process, once per Octane worker and on every PHP-FPM request.
     * @param  string  $checkedAt  Y-m-d H:i:s in timezone.
     * @param  list<string>  $masks  The built-in masks of the application.
     * @param  int  $customMasks  How many masks of the application's own there are too.
     */
    public function __construct(
        public string $process,
        public string $processStartedAt,
        public string $checkedAt,
        public string $timezone,
        public array $masks,
        public int $customMasks,
    ) {}
}
