# Development

Run `composer install`, `composer check`, `composer bench` and `composer audit --no-dev` on PHP 8.4 and 8.5. Tests use subprocess fixtures for native failure and race scenarios. The POSIX-specific scenarios require the relevant PHP extensions and filesystem support.
