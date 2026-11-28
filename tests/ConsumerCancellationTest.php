<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\ResourceStreamReadException;
use Componenta\Stdlib\Exception\ResourceStreamReadLineSizeLimitException;
use Componenta\Stdlib\Exception\ResourceStreamReadSizeLimitException;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;

it('preserves exceptions injected by the consumer and releases the file lock', function (string $method, string $kind): void {
    $path = tempnam(sys_get_temp_dir(), 'file-reader-cancel-');
    file_put_contents($path, "first\nsecond\n");
    $failure = match ($kind) {
        'size' => new ResourceStreamReadSizeLimitException(1),
        'line' => new ResourceStreamReadLineSizeLimitException(1),
        'read' => new ResourceStreamReadException('consumer error'),
    };

    try {
        $iterator = FileReader::$method($path, lock: FileReadLock::Shared);
        expect($iterator->current())->toBe($method === 'readLines' ? "first\n" : "first\nsecond\n");
        try {
            $iterator->throw($failure);
            $this->fail('Expected consumer cancellation.');
        } catch (Throwable $error) {
            expect($error)->toBe($failure);
        }

        expect($iterator->valid())->toBeFalse();
        $handle = fopen($path, 'r+b');
        try {
            expect(flock($handle, LOCK_EX | LOCK_NB))->toBeTrue();
        } finally {
            fclose($handle);
        }
    } finally {
        unlink($path);
    }
})->with(['readChunks', 'readLines'])->with(['size', 'line', 'read']);
