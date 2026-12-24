<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Tests\Online;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** A response body that breaks during the transfer. */
class FailingStream implements StreamInterface
{
    public function read(mixed $length): string
    {
        throw new RuntimeException('PRIVATE');
    }

    public function eof(): bool
    {
        return false;
    }

    public function __toString(): string
    {
        return '';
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
        return 0;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(mixed $offset, mixed $whence = SEEK_SET): void
    {
    }

    public function rewind(): void
    {
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(mixed $string): int
    {
        return 0;
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function getContents(): string
    {
        return '';
    }

    public function getMetadata(mixed $key = null)
    {
        return null;
    }
}
