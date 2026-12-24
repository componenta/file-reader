<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\InvalidFileException;
use Componenta\Stdlib\Exception\ResourceStreamReadException;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;
use PHPUnit\Framework\Assert;

test('adaptive file prefix reads only the selected total extent and closes the file', function (bool $more, FileReadLock $lock): void {
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-');
    Assert::assertIsString($path);
    try {
        $bytes = "ab\0cdefgh";
        Assert::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $probes = [];
        $result = FileReader::readAdaptivePrefix($path, 3, 7, static function (string $probe) use (&$probes, $more): bool {
            $probes[] = $probe;
            return $more;
        }, $lock);
        Assert::assertSame(["ab\0"], $probes);
        Assert::assertSame($more ? "ab\0cdef" : "ab\0", $result);

        $handle = fopen($path, 'r+b');
        Assert::assertIsResource($handle);
        try {
            Assert::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        } finally {
            fclose($handle);
        }
    } finally {
        unlink($path);
    }
})->with([false, true])->with([FileReadLock::None, FileReadLock::Shared]);

test('adaptive file prefix does not invoke its decision at EOF or the budget boundary', function (string $bytes, int $probe, int $budget, string $expected): void {
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-');
    Assert::assertIsString($path);
    try {
        file_put_contents($path, $bytes);
        Assert::assertSame($expected, FileReader::readAdaptivePrefix($path, $probe, $budget, static function (): never {
            throw new LogicException('No further bytes are allowed.');
        }));
    } finally {
        unlink($path);
    }
})->with([['', 3, 8, ''], ['ab', 3, 8, 'ab'], ['abcdef', 3, 3, 'abc']]);

test('adaptive file prefix continues on the original descriptor even if its path is replaced', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Replacing an open file is not generally supported on Windows.');
    }
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-');
    Assert::assertIsString($path);
    $old = $path . '.old';
    try {
        file_put_contents($path, 'original content');
        $result = FileReader::readAdaptivePrefix($path, 3, 10, static function (string $probe) use ($path, $old): bool {
            Assert::assertSame('ori', $probe);
            Assert::assertTrue(rename($path, $old));
            Assert::assertSame(16, file_put_contents($path, 'replaced content'));
            return true;
        });
        Assert::assertSame('original c', $result);
        Assert::assertSame('replaced content', file_get_contents($path));
    } finally {
        if (is_file($old)) {
            unlink($old);
        }
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('adaptive prefix preserves consumer exceptions even when they use reader exception types', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-');
    Assert::assertIsString($path);
    try {
        file_put_contents($path, 'abcdef');
        $cause = new ResourceStreamReadException('Consumer failed.');
        try {
            FileReader::readAdaptivePrefix($path, 3, 6, static function () use ($cause): never { throw $cause; }, FileReadLock::Shared);
            Assert::fail('Expected original callback exception.');
        } catch (Throwable $failure) {
            Assert::assertSame($cause, $failure);
        }

        $handle = fopen($path, 'r+b');
        Assert::assertIsResource($handle);
        try {
            Assert::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        } finally {
            fclose($handle);
        }
    } finally {
        unlink($path);
    }
});

test('adaptive prefix rejects invalid budgets before opening and rejects wrappers', function (): void {
    $callback = static function (): never { throw new LogicException('Unexpected callback.'); };
    foreach ([[0, 4], [-1, 4], [4, 3], [1, -1]] as [$probe, $budget]) {
        try {
            FileReader::readAdaptivePrefix('php://memory', $probe, $budget, $callback);
            Assert::fail('Invalid budget accepted.');
        } catch (InvalidArgumentException $failure) {
            Assert::assertStringContainsString('Probe size', $failure->getMessage());
        }
    }
    $this->expectException(InvalidFileException::class);
    FileReader::readAdaptivePrefix('php://memory', 3, 8, $callback);
});

test('adaptive native reads preserve the boundary, descriptor and combined failures', function (string $scenario): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support is required.');
    }
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-');
    Assert::assertIsString($path);
    try {
        file_put_contents($path, str_repeat('x', 100));
        $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/adaptive-native.php', $path, $scenario],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        Assert::assertIsResource($process);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        Assert::assertSame(0, proc_close($process), (string) $err);
        Assert::assertSame('', $err);
        Assert::assertSame("Adaptive native contract verified.\n", $out);
    } finally {
        unlink($path);
    }
})->with(['stop', 'extend', 'read', 'close']);


test('adaptive file prefix keeps the original bytes when the callback modifies its argument', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(6, file_put_contents($path, 'abcdef'));
        $result = FileReader::readAdaptivePrefix($path, 2, 4, static function (string &$probe): bool {
            $probe = 'changed';
            return true;
        });

        Assert::assertSame('abcd', $result);
    } finally {
        unlink($path);
    }
});

test('adaptive file prefix supports multiple exact extents on a single descriptor', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-stages-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(13, file_put_contents($path, 'abcdefghijklm'));
        $seen = [];
        $result = FileReader::readAdaptivePrefix($path, 2, 12, static function (string $prefix) use (&$seen): int|bool {
            $seen[] = $prefix;
            return match (strlen($prefix)) {
                2 => 5,
                5 => 8,
                8 => false,
                default => throw new LogicException('Unexpected extent.'),
            };
        }, FileReadLock::Shared);
        Assert::assertSame(['ab', 'abcde', 'abcdefgh'], $seen);
        Assert::assertSame('abcdefgh', $result);
        $handle = fopen($path, 'r+b');
        Assert::assertIsResource($handle);
        try {
            Assert::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        } finally {
            fclose($handle);
        }
    } finally {
        unlink($path);
    }
});

test('adaptive file prefix rejects invalid later extents without leaking the lock', function (int $next): void {
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-stages-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(8, file_put_contents($path, 'abcdefgh'));
        try {
            FileReader::readAdaptivePrefix($path, 3, 6, static fn (): int => $next, FileReadLock::Shared);
            Assert::fail('Invalid next extent accepted.');
        } catch (InvalidArgumentException) {
            $handle = fopen($path, 'r+b');
            Assert::assertIsResource($handle);
            try {
                Assert::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            } finally {
                fclose($handle);
            }
        }
    } finally {
        unlink($path);
    }
})->with([-1, 0, 3, 7]);

test('adaptive file prefix does not call the consumer for an incomplete later extent', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-stages-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(5, file_put_contents($path, 'abcde'));
        $seen = [];
        $value = FileReader::readAdaptivePrefix($path, 2, 9, static function (string $prefix) use (&$seen): int {
            $seen[] = $prefix;
            return 7;
        });
        Assert::assertSame('abcde', $value);
        Assert::assertSame(['ab'], $seen);
    } finally {
        unlink($path);
    }
});


test('adaptive file prefix rejects invalid callback types without leaking its lock', function (mixed $decision): void {
    $path = tempnam(sys_get_temp_dir(), 'file-prefix-type-');
    Assert::assertIsString($path);
    try {
        Assert::assertSame(10, file_put_contents($path, 'abcdefghij'));
        try {
            FileReader::readAdaptivePrefix($path, 2, 6, static fn (): mixed => $decision, FileReadLock::Shared);
            Assert::fail('An invalid callback result was accepted.');
        } catch (InvalidArgumentException $failure) {
            Assert::assertSame('Prefix decision must be a boolean or integer.', $failure->getMessage());
        }

        $handle = fopen($path, 'r+b');
        Assert::assertIsResource($handle);
        try {
            Assert::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        } finally {
            fclose($handle);
        }
    } finally {
        unlink($path);
    }
})->with([
    'null' => [null],
    'empty string' => [''],
    'numeric string' => ['3'],
    'float' => [3.0],
    'empty array' => [[]],
    'nonempty array' => [[1]],
    'object' => [new stdClass()],
]);
