<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\ResourceStreamReadException;
use Componenta\Stdlib\Exception\ResourceStreamReadLineSizeLimitException;
use Componenta\Stdlib\Exception\ResourceStreamReadSizeLimitException;
use Componenta\Stdlib\Exception\FileCloseException;
use Componenta\Stdlib\Exception\FileLineSizeLimitException;
use Componenta\Stdlib\Exception\FileReadException;
use Componenta\Stdlib\Exception\FileSizeLimitException;
use Componenta\Stdlib\Exception\FileUnavailableException;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileReadLock;
use Componenta\Stdlib\Tests\IdentityFault;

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

it('retains the native cause when the file cannot be closed', function (Throwable|false $failure): void {
    $path = tempnam(sys_get_temp_dir(), 'file-reader-close-');
    file_put_contents($path, 'data');
    IdentityFault::$closeFault = $failure;
    try {
        FileReader::read($path);
        $this->fail('Expected file closing to fail.');
    } catch (FileCloseException $error) {
        expect($error->getMessage())->toBe('Unable to close file.')
            ->and($error->getPrevious())->toBe($failure === false ? null : $failure)
            ->and($error->readFailure)->toBeNull()
            ->and($error->getCode())->toBe(0);
    } finally {
        IdentityFault::$closeFault = null;
        unlink($path);
    }
})->with([new ErrorException('Close warning.'), new ValueError('Close rejected.'), false]);

it('reports an unexpected close failure while retaining an earlier read failure', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'file-reader-close-');
    file_put_contents($path, 'data');
    $failure = new LogicException('Unexpected close failure.');
    IdentityFault::$closeFault = $failure;
    try {
        expect(fn () => FileReader::read($path))->toThrow($failure);

        try {
            FileReader::read($path, maxBytes: 1);
            $this->fail('Expected both reading and closing to fail.');
        } catch (FileCloseException $error) {
            expect($error->getPrevious())->toBe($failure)
                ->and($error->readFailure)->toBeInstanceOf(FileSizeLimitException::class)
                ->and($error->readFailure->getMessage())->toBe('File exceeds the byte limit.')
                ->and($error->readFailure->maxBytes)->toBe(1);
        }
    } finally {
        IdentityFault::$closeFault = null;
        unlink($path);
    }
});

it('retains the reported line limit and the cause of an unavailable path', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'file-reader-diagnostic-');
    file_put_contents($path, "abc\n");
    try {
        try {
            iterator_to_array(FileReader::readLines($path, maxLineBytes: 2));
            $this->fail('Expected the line to exceed the limit.');
        } catch (FileLineSizeLimitException $error) {
            expect($error->maxLineBytes)->toBe(2)
                ->and($error->getMessage())->toBe('File line exceeds the byte limit.');
        }
    } finally {
        unlink($path);
    }

    try {
        FileReader::read($path);
        $this->fail('Expected the absent file to be unavailable.');
    } catch (FileUnavailableException $error) {
        $cause = $error->getPrevious();
        expect($error->getMessage())->toBe('File does not exist or cannot be accessed.')
            ->and($cause)->toBeInstanceOf(ErrorException::class)
            ->and($cause->getCode())->toBe(0)
            ->and($cause->getSeverity())->toBe(E_WARNING);
    }
});

it('translates a streaming size failure after the file grows past its initial extent', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'file-reader-growth-');
    file_put_contents($path, 'ab');
    IdentityFault::$growOnInspect = 'c';
    try {
        $chunks = FileReader::readChunks($path, chunkSize: 1, maxBytes: 2);
        $delivered = '';
        try {
            foreach ($chunks as $chunk) {
                $delivered .= $chunk;
            }
            $this->fail('Expected the grown file to exceed its read budget.');
        } catch (FileSizeLimitException $error) {
            expect($delivered)->toBe('ab')->and($error->maxBytes)->toBe(2);
        }
    } finally {
        IdentityFault::$growOnInspect = null;
        unlink($path);
    }
});

it('translates a stalled stream read into the file reader exception', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'file-reader-stall-');
    file_put_contents($path, 'data');
    IdentityFault::$stallRead = true;
    try {
        expect(fn () => FileReader::read($path))->toThrow(FileReadException::class, 'no progress');
    } finally {
        IdentityFault::$stallRead = false;
        unlink($path);
    }
});
