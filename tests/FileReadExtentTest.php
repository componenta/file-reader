<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\FileReadException;
use Componenta\Stdlib\Internal\FileReadExtent;
use PHPUnit\Framework\Assert;

test('only a reliable nonnegative wide size may skip a nonempty absolute range', function (int $size, int $offset, int $length, int $integerBytes, bool $empty): void {
    Assert::assertSame($empty, FileReadExtent::rangeIsEmpty($size, $offset, $length, $integerBytes));
})->with([
    [5, 0, 0, 8, true],
    [5, 1, 0, 4, true],
    [5, 5, 1, 8, true],
    [5, 6, 1, 8, true],
    [5, 4, 1, 8, false],
    [0, 0, 1, 8, false],
    [0, 1, 1, 8, true],
    [-1, 1, 1, 8, false],
    [2, 4, 1, 4, false],
    [0, 1, 1, 4, false],
]);

test('tail verifies narrow length boundaries and returns exact bytes', function (string $content, int $size, int $length, int $integerBytes, ?string $expected): void {
    $stream = fopen('php://temp', 'w+b');
    Assert::assertIsResource($stream);
    try {
        Assert::assertSame(strlen($content), fwrite($stream, $content));
        rewind($stream);
        if ($expected === null) {
            try {
                FileReadExtent::readTail($stream, $size, $length, $integerBytes);
                Assert::fail('Unreliable size accepted.');
            } catch (FileReadException $error) {
                Assert::assertStringContainsString('length', $error->getMessage());
            }
        } else {
            Assert::assertSame($expected, FileReadExtent::readTail($stream, $size, $length, $integerBytes));
        }
    } finally {
        fclose($stream);
    }
})->with([
    ["a\0b", 3, 0, 4, ''],
    ["a\0b", -1, 0, 4, ''],
    ["a\0b", -1, 2, 4, null],
    ["a\0b", -1, 2, 8, null],
    ["a\0b", 0, 2, 4, null],
    ["a\0b", 1, 2, 4, null],
    ["a\0b", 2, 1, 4, null],
    ["a\0b", 4, 2, 4, null],
    ["a\0b", 3, 1, 4, 'b'],
    ["a\0b", 3, 2, 4, "\0b"],
    ["a\0b", 3, 3, 4, "a\0b"],
    ["a\0b", 3, 7, 4, "a\0b"],
    ['', 0, 2, 4, ''],
    ['', 0, 2, 8, ''],
    ["a\0b", 3, 2, 8, "\0b"],
    ["a\0b", 3, 7, 8, "a\0b"],
]);
