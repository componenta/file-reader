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
        if (!\Componenta\Stdlib\Tests\IdentityFault::$active || $result === false) {
            return $result;
        }
        return \Componenta\Stdlib\Tests\IdentityFault::apply($result, false);
    }

    function fopen(string $path, string $mode): mixed
    {
        $handle = \fopen($path, $mode);
        if (\Componenta\Stdlib\Tests\IdentityFault::$active && is_resource($handle)) {
            \Componenta\Stdlib\Tests\IdentityFault::$opened[] = $handle;
        }
        return $handle;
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

        public static function apply(array $stat, bool $named): array|false
        {
            $count = $named ? ++self::$named : ++self::$openedStats;
            $kind = $named ? 'named' : 'opened';
            if (!str_starts_with(self::$scenario, $kind . '-')) {
                return $stat;
            }
            $case = substr(self::$scenario, strlen($kind) + 1);
            if ($case === 'missing' || $count === 1) {
                $stat['ino'] = 0;
            } elseif ($count === 2) {
                if ($case === 'gone') {
                    return false;
                }
                if ($case === 'special') {
                    $stat['mode'] = 0040700;
                }
            }
            return $stat;
        }
    }
}
