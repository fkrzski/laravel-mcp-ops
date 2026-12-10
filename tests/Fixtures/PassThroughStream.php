<?php

declare(strict_types=1);

namespace Tests\Fixtures;

/**
 * Serves plain files through a stream wrapper, as Pest's read capture, vfsStream or dg/bypass-finals do, so PHP gives each fread() a single read of 8 KB at most.
 */
final class PassThroughStream
{
    private const string PROTOCOL = 'pass-through';

    /** @var resource|null */
    public mixed $context = null;

    /** @var resource */
    private mixed $handle;

    /**
     * The path of a plain file as this wrapper serves it.
     */
    public static function path(string $path): string
    {
        if (! in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        return self::PROTOCOL.'://'.$path;
    }

    public function stream_open(string $path, string $mode): bool
    {
        $handle = fopen($this->plainPath($path), $mode);

        if ($handle === false) {
            return false;
        }

        $this->handle = $handle;

        return true;
    }

    /**
     * @param  int<1, max>  $count
     */
    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_tell(): int|false
    {
        return ftell($this->handle);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        $plainPath = $this->plainPath($path);

        return file_exists($plainPath) ? stat($plainPath) : false;
    }

    private function plainPath(string $path): string
    {
        return substr($path, strlen(self::PROTOCOL.'://'));
    }
}
