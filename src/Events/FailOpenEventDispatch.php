<?php

/**
 * Shared fail-open dispatch helper for optional module listeners.
 *
 * Catches listener failures so a throwing listener cannot undo work that
 * already succeeded (for example a persisted document). Includes plain
 * `\Exception` subclasses such as CryptoGenException. `\Error` / `\TypeError`
 * and `\ErrorException` are re-thrown (`openemr.forbiddenCatchType`).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class FailOpenEventDispatch
{
    /**
     * @param array<string, mixed> $context Extra PSR-3 context (ids, etc.)
     * @return bool True when dispatch completed; false when a caught listener failure was logged
     */
    public static function dispatch(
        EventDispatcherInterface $dispatcher,
        LoggerInterface $logger,
        object $event,
        string $eventName,
        array $context = [],
    ): bool {
        try {
            $dispatcher->dispatch($event, $eventName);
            return true;
        } catch (\Throwable $e) { // @phpstan-ignore openemr.forbiddenCatchType (fail-open; Error/ErrorException re-thrown)
            if ($e instanceof \Error || $e instanceof \ErrorException) {
                throw $e;
            }
            $logger->error($eventName . ' listener failed', [
                ...$context,
                'event' => $eventName,
                'listener' => self::resolveListenerClass($e),
                'exception' => $e,
            ]);
            return false;
        }
    }

    /**
     * Best-effort listener identity from the exception stack (class method,
     * or "closure" when the listener was an anonymous function).
     */
    public static function resolveListenerClass(\Throwable $e): string
    {
        foreach ($e->getTrace() as $frame) {
            $class = $frame['class'] ?? null;
            $function = $frame['function'];
            $isClosure = str_contains($function, '{closure');
            if ($isClosure) {
                // PHP attributes static closures to the enclosing class in the trace.
                if (is_string($class) && !self::isInternalFrame($class)) {
                    return $class . '::{closure}';
                }
                return 'closure';
            }
            if (is_string($class) && !self::isInternalFrame($class)) {
                return $class;
            }
        }

        return 'unknown';
    }

    private static function isInternalFrame(string $class): bool
    {
        if ($class === self::class) {
            return true;
        }
        if (str_starts_with($class, 'Symfony\\Component\\EventDispatcher\\')) {
            return true;
        }
        return str_starts_with($class, 'OpenEMR\\Events\\') && str_ends_with($class, 'Notifier');
    }
}
