<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\FileReadException;
use Componenta\Stdlib\ResourceStreamReader;
use Componenta\Stdlib\ResourceStreamReadMode;
use Componenta\Stdlib\StreamReadOperations;

/** @internal Resolve size-sensitive reads without trusting narrow stat integers. */
final class FileReadExtent
{
    private function __construct() {}

    public static function rangeIsEmpty(int $size, int $offset, int $length, int $integerBytes): bool
    {
        return $length === 0 || ($integerBytes > 4 && $size >= 0 && $offset > 0 && $offset >= $size);
    }

    /** @param resource $handle An already-open file at its initial position. */
    public static function readTail(mixed $handle, int $size, int $length, int $integerBytes): string
    {
        if ($length === 0) {
            return '';
        }
        if ($size < 0) {
            throw new FileReadException('File length cannot be represented.');
        }
        // A wrapped stat size can also be nonnegative on 32-bit PHP.
        // Verify its last byte and EOF before treating it as the end.
        $verifySize = $integerBytes === 4;
        if ($verifySize) {
            if (!StreamReadOperations::matchesEnd(
                $size,
                static fn (int $offset, int $count): string => ResourceStreamReader::readRange(
                    $handle, $offset, $count, ResourceStreamReadMode::Consume,
                ),
            )) {
                throw new FileReadException('Unable to verify reported file length.');
            }
        }
        $length = min($size, $length);
        if ($length === 0) {
            return '';
        }
        return $verifySize || $size > $length
            ? ResourceStreamReader::readRange($handle, $size - $length, $length, ResourceStreamReadMode::Consume)
            : ResourceStreamReader::readPrefix($handle, $length, ResourceStreamReadMode::Consume);
    }
}
