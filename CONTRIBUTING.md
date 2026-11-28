# Development

Run `composer install`, `composer check`, `composer bench` and `composer audit --abandoned=report` on PHP 8.4 and 8.5. Tests use subprocess fixtures for native failure and race scenarios. The POSIX-specific scenarios require the relevant PHP extensions and filesystem support.

PHPBench 1.x currently brings in the abandoned `doctrine/annotations` package for development only. Composer reports abandoned packages without failing the job; security advisories remain errors. This library has no runtime package dependencies.
