# Componenta File Reader

[Русский](README.ru.md)

Read local regular files with an explicit byte limit. Supports complete reads and bounded prefixes without depending on MIME detection, image processing, PSR-7 or a DI container.

## Installation

```sh
composer require componenta/file-reader:^1.0
```

Requires PHP 8.4 or later (within PHP 8.x). No runtime package dependencies.

## Quick start

```php
use Componenta\Stdlib\FileReader;

$content = FileReader::read($authorizedPath, maxBytes: 1024 * 1024);
$prefix = FileReader::readPrefix($authorizedPath, maxBytes: 8192);
```

The application must authorize the path before reading. Only local regular files are supported; symlinks to regular files are allowed. The caller owns neither a new handle nor an obligation to close one: the reader opens and closes its own handle and never modifies the file.

## [`FileReader`](src/FileReader.php)

Stateless utility with two static operations.

### `read()`

`read(string $path, int $maxBytes): string`

Reads the entire file from its beginning. Rejects a file that exceeds the byte limit, including growth during the read. Does not return a truncated successful result.

| Argument | Description |
| --- | --- |
| `$path` | Caller-authorized local regular file path. Absolute or relative. |
| `$maxBytes` | Maximum permitted size in bytes; nonnegative. Zero permits only an empty file. |

**Returns:** Binary-safe file contents, or an empty string for an empty file.

**Exceptions:** `InvalidArgumentException` for a negative limit; `FileExceptionInterface` for acquisition, I/O or size-limit failures (including `FileSizeLimitException`).

### `readPrefix()`

`readPrefix(string $path, int $maxBytes): string`

Reads at most the requested number of bytes from the beginning. A longer file is allowed.

| Argument | Description |
| --- | --- |
| `$path` | Caller-authorized local regular file path. Absolute or relative. |
| `$maxBytes` | Maximum bytes returned; nonnegative. Zero still validates and opens the file, but returns no bytes. |

**Returns:** Binary-safe prefix, which may be shorter than the limit at EOF.

**Exceptions:** `InvalidArgumentException` for a negative limit; `FileExceptionInterface` for acquisition or I/O failures. Exceeding the limit is not itself an error for a prefix.

## Exceptions

All expected file failures implement [`FileExceptionInterface`](src/Exception/FileExceptionInterface.php), in `Componenta\Stdlib\Exception`.

| Exception | Meaning |
| --- | --- |
| `InvalidFileException` | Invalid path, unsupported wrapper or nonregular file. |
| `FileUnavailableException` | Path cannot be resolved or accessed. |
| `FileReadException` | Opening, inspecting, reading or closing the handle failed. |
| `FileSizeLimitException` | A complete read would exceed the requested byte limit. |

`FileSizeLimitException::$maxBytes` is the rejected limit in bytes. `FileReadException::$readFailure` is the earlier failure if closing also failed; `getPrevious()` retains the closing cause or underlying native error when available. Unexpected programming errors are not converted into ordinary file failures when cleanup succeeds.

```php
use Componenta\Stdlib\Exception\FileExceptionInterface;
use Componenta\Stdlib\Exception\FileSizeLimitException;
use Componenta\Stdlib\FileReader;

try {
    $content = FileReader::read($authorizedPath, maxBytes: 1024 * 1024);
} catch (FileSizeLimitException $error) {
    // Reject oversized content.
} catch (FileExceptionInterface $error) {
    // Handle file acquisition or I/O failure.
}
```

## Limits and security

URLs, stream wrappers, paths containing NUL, directories and special files are rejected. The reader verifies file type and checks identity where supported; stale path resolution can trigger invalidation of PHP's realpath cache. These checks are not an authorization boundary and cannot eliminate filesystem races. The file may change in place during reading; the reader does not lock it or promise an atomic filesystem snapshot. A byte limit is not an absolute memory or execution-time limit. Native platform behavior and available filesystem identity information affect these guarantees.
