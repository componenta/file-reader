<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests;

use Componenta\Stdlib\Exception\FileReadException;
use Componenta\Stdlib\Exception\FileSizeLimitException;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class NarrowFileSizeTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNarrowFileSizesDoNotSilentlyTruncateRangesOrReturnFalseTails(): void
    {
        require __DIR__ . '/fixtures/narrow-file-size.php';

        $path = tempnam(sys_get_temp_dir(), 'file-narrow-size-');
        self::assertIsString($path);
        $bytes = "ab\0cdef";
        try {
            self::assertSame(strlen($bytes), file_put_contents($path, $bytes));

            foreach ([-1, 0, 2] as $reported) {
                $GLOBALS['reportedSize'] = $reported;
                self::assertSame($bytes, FileReader::read($path));
                self::assertSame(substr($bytes, 0, 3), FileReader::readPrefix($path, 3));
                self::assertSame(substr($bytes, 4, 3), FileReader::readRange($path, 4, 3));
                self::assertSame('', FileReader::readRange($path, 100, 2));
                self::assertSame('', FileReader::readTail($path, 0));
                self::assertSame($bytes, implode('', iterator_to_array(FileReader::readChunks($path, 2))));

                try {
                    FileReader::read($path, 3);
                    self::fail('A wrapped reported size bypassed the complete read limit.');
                } catch (FileSizeLimitException $error) {
                    self::assertSame(3, $error->maxBytes);
                }

                try {
                    FileReader::readTail($path, 2, FileReadLock::Shared);
                    self::fail('A truncated size was accepted as an actual file end.');
                } catch (FileReadException $error) {
                    self::assertStringContainsString('length', $error->getMessage());
                }

                $handle = fopen($path, 'r+b');
                self::assertIsResource($handle);
                try {
                    self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
                } finally {
                    fclose($handle);
                }
            }

            $GLOBALS['reportedSize'] = strlen($bytes);
            self::assertSame(substr($bytes, -3), FileReader::readTail($path, 3));
            self::assertSame($bytes, FileReader::readTail($path, 10));
            self::assertSame('f', FileReader::readTail($path, 1));
            self::assertSame(0, file_put_contents($path, ''));
            $GLOBALS['reportedSize'] = 0;
            self::assertSame('', FileReader::readTail($path, 1));
        } finally {
            unset($GLOBALS['reportedSize']);
            unlink($path);
        }
    }
}
