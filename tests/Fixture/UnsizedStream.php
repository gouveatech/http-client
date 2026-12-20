<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient\Tests\Fixture;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** A forward-only readable stream with unknown size, optionally failing on read. */
class UnsizedStream implements StreamInterface
{
    private int $position = 0;

    public function __construct(private readonly string $data, private readonly bool $throwOnRead = false)
    {
    }

    public function __toString(): string
    {
        return $this->data;
    }

    public function close(): void
    {
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= strlen($this->data);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('Not seekable.');
    }

    public function rewind(): void
    {
        throw new RuntimeException('Not seekable.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Not writable.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        if ($this->throwOnRead) {
            throw new RuntimeException('Synthetic read failure.');
        }
        $chunk = substr($this->data, $this->position, $length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        return $this->read(PHP_INT_MAX);
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
