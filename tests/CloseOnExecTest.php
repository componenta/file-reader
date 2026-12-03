<?php

declare(strict_types=1);

use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;
use PHPUnit\Framework\Assert;

test('a child exec cannot retain a reader descriptor or its shared lock', function (): void {
    if (PHP_OS_FAMILY !== 'Linux' || !is_dir('/proc/self/fd') || !function_exists('proc_open')) {
        $this->markTestSkipped('Linux descriptor and subprocess support is required.');
    }
    $path = tempnam(sys_get_temp_dir(), 'file-reader-exec-');
    Assert::assertIsString($path);
    $process = null;
    $pipes = [];
    $chunks = null;
    try {
        $path = realpath($path);
        Assert::assertIsString($path);
        Assert::assertSame(6, file_put_contents($path, 'abcdef'));
        $chunks = FileReader::readChunks($path, 2, lock: FileReadLock::Shared);
        Assert::assertSame('ab', $chunks->current());

        $probe = <<<'PHP'
foreach (glob('/proc/self/fd/*') as $fd) {
    if (@readlink($fd) === $argv[1]) {
        echo "inherited\n";
        break;
    }
}
echo "ready\n";
fflush(STDOUT);
fgets(STDIN);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $probe, $path],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        Assert::assertIsResource($process);
        // Keep the child alive while releasing the parent's generator.
        stream_set_timeout($pipes[1], 5);
        Assert::assertSame("ready\n", fgets($pipes[1]), 'Child inherited an owned file descriptor.');
        $chunks = null;
        $handle = fopen($path, 'r+b');
        Assert::assertIsResource($handle);
        try {
            Assert::assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'Child retained the shared lock.');
        } finally {
            fclose($handle);
        }
        fclose($pipes[0]);
        unset($pipes[0]);
        Assert::assertSame('', stream_get_contents($pipes[2]));
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        $pipes = [];
        Assert::assertSame(0, proc_close($process));
        $process = null;
    } finally {
        $chunks = null;
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        if (is_string($path) && is_file($path)) {
            unlink($path);
        }
    }
});
