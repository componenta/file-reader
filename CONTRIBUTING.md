# Development

Run `composer install`, `composer check`, `composer bench` and `composer audit --abandoned=report` on PHP 8.4 and 8.5. Tests use subprocess fixtures for native failure and race scenarios. The POSIX-specific scenarios require the relevant PHP extensions and filesystem support.

PHPBench 1.x currently brings in the abandoned `doctrine/annotations` package for development only. Composer reports abandoned packages without failing the job. Security advisories remain errors. File Reader uses `componenta/resource-stream-reader` 2.x at runtime.

CI runs functional checks on Linux and Windows on both PHP versions. POSIX-only FIFO, permission, sparse-file and same-process locking scenarios skip when the required platform capabilities are unavailable. Performance measurements run on Linux only; the Windows job does not impose Linux benchmark expectations.
