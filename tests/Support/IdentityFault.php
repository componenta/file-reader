<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    // Test-only overrides. Outside these cases every call delegates unchanged.
    function stat(string $path): array|false
    {
        $result = \stat($path);
        if (!\Componenta\Stdlib\Tests\IdentityFault::$active || $result === false) {
            return $result;
        }
        return \Componenta\Stdlib\Tests\IdentityFault::apply($result, true);
    }

    function fstat($handle): array|false
    {
        $result = \fstat($handle);
        $growth = \Componenta\Stdlib\Tests\IdentityFault::$growOnInspect;
        if ($result !== false && $growth !== null) {
            \Componenta\Stdlib\Tests\IdentityFault::$growOnInspect = null;
            $path = \stream_get_meta_data($handle)['uri'];
            if (\file_put_contents($path, $growth, FILE_APPEND) !== strlen($growth)) {
                throw new \LogicException('The test file could not be extended.');
            }
        }
        if (!\Componenta\Stdlib\Tests\IdentityFault::$active || $result === false) {
            return $result;
        }
        return \Componenta\Stdlib\Tests\IdentityFault::apply($result, false);
    }

    function fread($handle, int $length): string|false
    {
        return \Componenta\Stdlib\Tests\IdentityFault::$stallRead ? '' : \fread($handle, $length);
    }

    function fopen(string $path, string $mode): mixed
    {
        $handle = \fopen($path, $mode);
        if (\Componenta\Stdlib\Tests\IdentityFault::$active && is_resource($handle)) {
            \Componenta\Stdlib\Tests\IdentityFault::$opened[] = $handle;
        }
        return $handle;
    }

    function fclose($handle): bool
    {
        $closed = \fclose($handle);
        $fault = \Componenta\Stdlib\Tests\IdentityFault::$closeFault;
        if ($fault instanceof \Throwable) {
            throw $fault;
        }
        return $fault === false ? false : $closed;
    }
}

namespace Componenta\Stdlib\Tests {
    final class IdentityFault
    {
        public static bool $active = false;
        public static string $scenario = '';
        public static int $named = 0;
        public static int $openedStats = 0;
        public static array $opened = [];
        public static \Throwable|false|null $closeFault = null;
        public static ?string $growOnInspect = null;
        public static bool $stallRead = false;

        public static function apply(array $stat, bool $named): array|false
        {
            $count = $named ? ++self::$named : ++self::$openedStats;
            $kind = $named ? 'named' : 'opened';
            if (!str_starts_with(self::$scenario, $kind . '-')) {
                return $stat;
            }
            $case = substr(self::$scenario, strlen($kind) + 1);
            if ($case === 'device-changed') {
                $stat['dev'] ^= 1;
                return $stat;
            }
            if ($case === 'inode-changed') {
                ++$stat['ino'];
                return $stat;
            }
            if ($case === 'missing' || $count === 1) {
                $stat['ino'] = 0;
            } elseif ($count === 2) {
                if ($case === 'gone') {
                    return false;
                }
                if ($case === 'warning') {
                    throw new \ErrorException('Metadata inspection warning.', severity: E_WARNING);
                }
                if ($case === 'special') {
                    $stat['mode'] = 0040700;
                }
            }
            return $stat;
        }
    }
}
