<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Dto\Logs;

/**
 * What the requests tool reads of a line of an access log: the address, the headers and the query string of the request stay behind.
 */
final readonly class HandledRequestDto
{
    /**
     * @param  string  $day  Y-m-d, in the timezone of the application.
     * @param  string  $time  H:i:s, in the timezone of the application.
     * @param  string  $method  Upper case, as Laravel routes it.
     * @param  string  $uri  The request URI without its query string, as the client sent it.
     * @param  int  $status  The status the server answered with.
     * @param  float|null  $duration  How long the server took to answer, in seconds; null when the log gives none.
     * @param  int|null  $size  The bytes of the response body the server sent; null when the log gives none.
     */
    public function __construct(
        public string $day,
        public string $time,
        public string $method,
        public string $uri,
        public int $status,
        public ?float $duration,
        public ?int $size,
    ) {}
}
