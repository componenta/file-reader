<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Benchmarks;

use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;
use PhpBench\Attributes as Bench;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
final class FileReaderBench
{
    private string $small;
    private string $large;
    private string $lines;

    public function setUp(): void
    {
        $this->small = $this->fixture(1024);
        $this->large = $this->fixture(1048576);
        $this->lines = $this->fixture(1048576);
        if (file_put_contents($this->lines, str_repeat(str_repeat('a', 1023) . "\n", 1024)) !== 1048576) {
            throw new \RuntimeException('Cannot write line fixture.');
        }
    }

    public function tearDown(): void
    {
        unlink($this->small);
        unlink($this->large);
        unlink($this->lines);
    }

    private function fixture(int $size): string
    {
        $path = tempnam(sys_get_temp_dir(), 'file-reader-bench-');
        if ($path === false) {
            throw new \RuntimeException('Cannot create fixture.');
        }
        if (file_put_contents($path, str_repeat('a', $size)) !== $size) {
            unlink($path);
            throw new \RuntimeException('Cannot write fixture.');
        }
        return $path;
    }

    public function benchReadSmall(): void
    {
        FileReader::read($this->small, 1024);
    }

    public function benchReadSmallShared(): void
    {
        FileReader::read($this->small, 1024, FileReadLock::Shared);
    }

    public function benchReadSmallSharedNonBlocking(): void
    {
        FileReader::read($this->small, 1024, FileReadLock::SharedNonBlocking);
    }

    public function benchReadLarge(): void
    {
        FileReader::read($this->large, 1048576);
    }

    public function benchPrefixLarge(): void
    {
        FileReader::readPrefix($this->large, 8192);
    }

    public function benchHugeLimitSmallFile(): void
    {
        FileReader::read($this->small, PHP_INT_MAX);
    }

    public function benchReadUnlimited(): void
    {
        FileReader::read($this->large);
    }

    public function benchReadRange(): void
    {
        FileReader::readRange($this->large, 500000, 8192);
    }

    public function benchReadTail(): void
    {
        FileReader::readTail($this->large, 8192);
    }

    public function benchReadChunks(): void
    {
        foreach (FileReader::readChunks($this->large) as $chunk) {
            strlen($chunk);
        }
    }

    public function benchReadSmallChunks(): void
    {
        foreach (FileReader::readChunks($this->large, 1024) as $chunk) {
            strlen($chunk);
        }
    }

    public function benchReadByteChunks(): void
    {
        foreach (FileReader::readChunks($this->small, 1) as $chunk) {
            strlen($chunk);
        }
    }

    public function benchReadOddChunks(): void
    {
        foreach (FileReader::readChunks($this->large, 8191) as $chunk) {
            strlen($chunk);
        }
    }

    public function benchReadLines(): void
    {
        foreach (FileReader::readLines($this->lines, maxLineBytes: 1024) as $line) {
            strlen($line);
        }
    }
}
