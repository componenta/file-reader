<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fread($handle, int $length): string|false
    {
        $GLOBALS['adaptiveRequests'][] = [$length, get_resource_id($handle)];
        if ($GLOBALS['adaptiveFailure'] === 'read' && count($GLOBALS['adaptiveRequests']) > 1) {
            throw new \ErrorException('Simulated read failure after probe.');
        }
        // Real short reads: the initial probe must still arrive whole.
        return \fread($handle, min($length, 11));
    }

    function fclose($handle): bool
    {
        $GLOBALS['adaptiveCloses']++;
        $result = \fclose($handle);
        if ($GLOBALS['adaptiveFailure'] === 'close') {
            throw new \ErrorException('Simulated close failure.');
        }
        return $result;
    }
}

namespace {
    use Componenta\Stdlib\Exception\FileCloseException;
    use Componenta\Stdlib\Exception\FileReadException;
    use Componenta\Stdlib\Exception\ResourceStreamReadException;
    use Componenta\Stdlib\FileReader;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    $path = $_SERVER['argv'][1];
    $scenario = $_SERVER['argv'][2];
    $GLOBALS['adaptiveRequests'] = [];
    $GLOBALS['adaptiveCloses'] = 0;
    $GLOBALS['adaptiveFailure'] = 'none';
    $caller = static function (): never { throw new LogicException('Native warning leaked.'); };
    set_error_handler($caller);

    try {
        $cause = new ResourceStreamReadException('Consumer decision failed.');
        if ($scenario === 'close') {
            $GLOBALS['adaptiveFailure'] = 'close';
            try {
                FileReader::readAdaptivePrefix($path, 33, 80, static function () use ($cause): never { throw $cause; });
                throw new LogicException('Combined failure was swallowed.');
            } catch (FileCloseException $error) {
                if ($error->readFailure !== $cause || !$error->getPrevious() instanceof ErrorException
                    || $error->getPrevious()->getMessage() !== 'Simulated close failure.') {
                    throw new LogicException('Original consumer failure or close failure was lost.', previous: $error);
                }
            }
        } elseif ($scenario === 'read') {
            try {
                FileReader::readAdaptivePrefix($path, 33, 80, static function (string $probe): bool {
                    if ($probe !== str_repeat('x', 33)) {
                        throw new LogicException('Incomplete probe.');
                    }
                    $GLOBALS['adaptiveFailure'] = 'read';
                    return true;
                });
                throw new LogicException('Read failure was swallowed.');
            } catch (FileReadException $error) {
                if (!$error->getPrevious() instanceof ErrorException
                    || $error->getPrevious()->getMessage() !== 'Simulated read failure after probe.') {
                    throw new LogicException('Original native read failure was lost.', previous: $error);
                }
            }
        } else {
            $more = $scenario === 'extend';
            $expected = $more ? 80 : 33;
            $result = FileReader::readAdaptivePrefix($path, 33, 80, static function (string $probe) use ($more): bool {
                if ($probe !== str_repeat('x', 33)) {
                    throw new LogicException('Incomplete probe.');
                }
                return $more;
            });
            if ($result !== str_repeat('x', $expected)) {
                throw new LogicException('Wrong prefix returned.');
            }

            // The final requested chunk cannot extend beyond the selected
            // boundary even when native reads return fewer bytes than requested.
            $position = 0;
            foreach ($GLOBALS['adaptiveRequests'] as [$length]) {
                $boundary = $position < 33 ? 33 : $expected;
                if ($length > $boundary - $position) {
                    throw new LogicException('Native read exceeded selected boundary.');
                }
                $position += min($length, 11);
            }
            if ($position !== $expected) {
                throw new LogicException('Unexpected total bytes requested.');
            }
        }
        $ids = array_unique(array_column($GLOBALS['adaptiveRequests'], 1));
        $installed = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        if (count($ids) !== 1 || $GLOBALS['adaptiveCloses'] !== 1 || $installed !== $caller) {
            throw new LogicException('The operation did not retain one descriptor and restore ownership.');
        }
        echo "Adaptive native contract verified.\n";
    } finally {
        restore_error_handler();
    }
}
