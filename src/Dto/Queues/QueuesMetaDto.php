<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Queues;

use Fkrzski\LaravelMcpOps\Enums\Queues\QueuesViewEnum;

final readonly class QueuesMetaDto
{
    /**
     * @param  string  $checkedAt  Y-m-d H:i:s in timezone, as every time in the answer.
     * @param  list<string>  $masks  The built-in masks applied to the names, tags and exceptions.
     * @param  int  $customMasks  How many masks of the application's own were applied too.
     */
    public function __construct(
        public QueuesViewEnum $view,
        public string $checkedAt,
        public string $timezone,
        public HorizonRetentionDto $retention,
        public array $masks,
        public int $customMasks,
    ) {}
}
