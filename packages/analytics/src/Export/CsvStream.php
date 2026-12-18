<?php

declare(strict_types=1);

namespace Preflow\Analytics\Export;

use Psr\Http\Message\StreamInterface;

/**
 * A response body that pulls its text from a generator while it is read, so a table the size of
 * a year of pages goes out as it is read from the database and never sits in memory whole. Not
 * seekable, with no known size (the answer goes out chunked); nothing is read before the first read.
 *
 * @since 0.107.0
 */
final class CsvStream implements StreamInterface
{
    private string $buffer = '';
    private int $position = 0;
    private bool $closed = false;

    /** @param \Iterator<int, string> $chunks */
    public function __construct(private \Iterator $chunks)
    {
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (\Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        $this->closed = true;
        $this->buffer = '';
    }

    public function detach()
    {
        $this->close();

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
        return $this->closed || ($this->buffer === '' && !$this->chunks->valid());
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('A CSV export stream cannot seek.');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('A CSV export stream cannot be rewound.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('A CSV export stream is read only.');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new \RuntimeException('The CSV export stream is closed.');
        }
        while (strlen($this->buffer) < $length && $this->chunks->valid()) {
            $this->buffer .= $this->chunks->current();
            $this->chunks->next();
        }
        $out = substr($this->buffer, 0, $length);
        $this->buffer = (string) substr($this->buffer, strlen($out));
        $this->position += strlen($out);

        return $out;
    }

    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $out .= $this->read(8192);
        }

        return $out;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
