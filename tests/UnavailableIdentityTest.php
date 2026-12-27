<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests {
    use Componenta\Stdlib\Exception\FileReadException;
    use Componenta\Stdlib\Exception\FileUnavailableException;
    use Componenta\Stdlib\Exception\InvalidFileException;
    use Componenta\Stdlib\FileReadLock;
    use Componenta\Stdlib\FileReader;
    use PHPUnit\Framework\Assert;

    test('local file reads retry missing identifiers and fail before exposing bytes when identity is unavailable', function (string $scenario): void {
        $path = tempnam(sys_get_temp_dir(), 'file-reader-identity-');
        Assert::assertIsString($path);
        file_put_contents($path, "original\0data");
        IdentityFault::$scenario = $scenario;
        IdentityFault::$named = IdentityFault::$openedStats = 0;
        IdentityFault::$opened = [];
        IdentityFault::$active = true;
        try {
            $expected = match (true) {
                str_ends_with($scenario, '-transient') => null,
                str_ends_with($scenario, '-special') => InvalidFileException::class,
                str_starts_with($scenario, 'named-') => FileUnavailableException::class,
                default => FileReadException::class,
            };
            $actual = null;
            $bytes = null;
            try {
                $bytes = FileReader::read($path, lock: FileReadLock::Shared);
            } catch (\Throwable $error) {
                $actual = $error;
            }
            if ($expected === null) {
                Assert::assertNull($actual);
                Assert::assertSame("original\0data", $bytes);
                Assert::assertCount(1, IdentityFault::$opened);
            } else {
                Assert::assertInstanceOf($expected, $actual);
                Assert::assertNull($bytes);
                Assert::assertCount(str_starts_with($scenario, 'named-') ? 0 : 1, IdentityFault::$opened);
                $message = match ($scenario) {
                    'named-special', 'opened-special' => 'Source is not a regular file.',
                    'named-missing', 'named-gone', 'named-warning' => 'Cannot establish source file identity.',
                    'opened-device-changed', 'opened-inode-changed' => 'File changed during opening.',
                    default => 'Cannot establish opened file identity.',
                };
                Assert::assertSame($message, $actual->getMessage());
                Assert::assertSame(0, $actual->getCode());
                if ($scenario === 'named-warning') {
                    $previous = $actual->getPrevious();
                    Assert::assertInstanceOf(\ErrorException::class, $previous);
                    Assert::assertSame('Metadata inspection warning.', $previous->getMessage());
                } else {
                    Assert::assertNull($actual->getPrevious());
                }
            }
            if (str_starts_with($scenario, 'named-')) {
                Assert::assertGreaterThanOrEqual(2, IdentityFault::$named);
            } elseif (!str_ends_with($scenario, '-changed')) {
                Assert::assertGreaterThanOrEqual(2, IdentityFault::$openedStats);
            }
            foreach (IdentityFault::$opened as $handle) {
                Assert::assertFalse(is_resource($handle), 'Owned read descriptor leaked.');
            }
            $probe = \fopen($path, 'r+b');
            Assert::assertIsResource($probe);
            try {
                Assert::assertTrue(flock($probe, LOCK_EX | LOCK_NB));
            } finally {
                fclose($probe);
            }
        } finally {
            IdentityFault::$active = false;
            foreach (IdentityFault::$opened as $handle) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
            IdentityFault::$opened = [];
            unlink($path);
        }
    })->with(['named-missing', 'named-transient', 'named-gone', 'named-special', 'named-warning',
        'opened-missing', 'opened-transient', 'opened-gone', 'opened-special',
        'opened-device-changed', 'opened-inode-changed']);
}
