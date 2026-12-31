<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;

/**
 * Where a recorder writes: a channel of config/logging.php, or a file of its own and no channel of the application.
 */
final readonly class RecordLogger
{
    public function __construct(private LogManager $logManager) {}

    /**
     * @param  string  $path  The file of its own the records go to without a channel, rotated daily and kept 14 days.
     */
    public function to(?string $channel, string $path): LoggerInterface
    {
        /** @var Logger $logger */
        $logger = $channel === null
            ? $this->logManager->build(['driver' => 'daily', 'path' => $path, 'days' => 14])
            : $this->logManager->channel($channel);

        // Monolog itself, as a MessageLogged listener, such as the breadcrumbs of an error tracker, would send the record out.
        return $logger->getLogger();
    }
}
