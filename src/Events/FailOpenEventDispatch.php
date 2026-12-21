<?php

/**
 * Shared fail-open dispatch helper for listeners told about work that already succeeded.
 *
 * Each listener is called on its own, so one that fails doesn't stop the ones after it, and the
 * helper knows which one failed. Catches named recoverable listener runtime failures so a
 * throwing listener cannot undo work that already succeeded (for example a persisted document).
 * `\LogicException` is not caught (coding error). `\Error`, `\TypeError`, and `\ErrorException`
 * are not caught (see `openemr.forbiddenCatchType`).
 *
 * Fail-open only holds once that work has committed, so the helper refuses to dispatch while a
 * transaction is open on the application connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Supermagnum
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events;

use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ListenerRegistry;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class FailOpenEventDispatch
{
    /**
     * @param array<string, mixed> $context Extra PSR-3 context (ids, etc.)
     * @return bool True when every listener completed; false when a caught listener failure was logged
     *
     * @throws \LogicException when a transaction is open, so the work may not commit
     */
    public static function dispatch(
        EventDispatcherInterface $dispatcher,
        LoggerInterface $logger,
        object $event,
        string $eventName,
        array $context = [],
    ): bool {
        return self::dispatchEach($dispatcher, $logger, $event, $eventName, $context) === [];
    }

    /**
     * Calls each listener in turn, as the dispatcher would, honoring a stopped event, and catches
     * a listener's recoverable failure on its own so the listeners after it still run.
     *
     * @param array<string, mixed> $context Extra PSR-3 context (ids, etc.)
     * @return list<ListenerFailure> the listeners that failed, each logged; empty when all completed
     *
     * @throws \LogicException when a transaction is open, so the work may not commit
     */
    public static function dispatchEach(
        EventDispatcherInterface $dispatcher,
        LoggerInterface $logger,
        object $event,
        string $eventName,
        array $context = [],
    ): array {
        // A listener would hear of work that may yet roll back, and a database failure in one would
        // be swallowed while the open transaction is already lost. Dispatch after the outermost commit.
        self::refuseInsideTransaction($eventName);
        if (!$dispatcher instanceof ListenerRegistry) {
            // A dispatcher that can't list its listeners is called whole; the first failure stops it.
            try {
                $dispatcher->dispatch($event, $eventName);
                return [];
            } catch (\RuntimeException | CryptoGenException $e) {
                return [self::failed($logger, $eventName, self::resolveListenerClass($e), $e, $context)];
            }
        }
        try {
            $listeners = $dispatcher->getListeners($eventName);
        } catch (\RuntimeException | CryptoGenException $e) {
            // A lazy listener ([factory, method]) is built while the listeners are listed. When its
            // factory fails, none of them can be called: one failure, as for a dispatcher that can't
            // list its listeners, so the saved work is still reported as saved.
            self::forgetListenerList($dispatcher, $eventName);
            return [self::failed($logger, $eventName, self::resolveListenerClass($e), $e, $context)];
        }
        $failures = [];
        foreach ($listeners as $listener) {
            // With an event name, each entry is one listener; only without one does it nest by event.
            if (!is_callable($listener)) {
                continue;
            }
            // A stopped event ends the run, as EventDispatcher::callListeners() does. OpenEMR's events
            // extend Symfony's Event, whose stopPropagation() sets this.
            if ($event instanceof Event && $event->isPropagationStopped()) {
                break;
            }
            try {
                $listener($event, $eventName, $dispatcher);
            } catch (\RuntimeException | CryptoGenException $e) {
                $failures[] = self::failed($logger, $eventName, self::describe($listener), $e, $context);
            }
        }
        return $failures;
    }

    /**
     * Symfony's dispatcher caches an event's listener list as empty before it builds the lazy
     * listeners, and keeps that empty list when a factory throws, so every later dispatch of the
     * event would find no listeners even once the factory works. This clears the cache, so the next
     * dispatch builds them again. Symfony has no public call that clears it without building the
     * lazy listeners, hence the bound closure; it touches only Symfony's own dispatcher.
     */
    private static function forgetListenerList(ListenerRegistry $dispatcher, string $eventName): void
    {
        if (!$dispatcher instanceof EventDispatcher) {
            return;
        }
        $forget = \Closure::bind(static function (EventDispatcher $dispatcher, string $eventName): void {
            unset($dispatcher->sorted[$eventName], $dispatcher->optimized[$eventName]);
        }, null, EventDispatcher::class);
        $forget($dispatcher, $eventName);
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

    /**
     * Logs a listener's failure and returns it.
     *
     * @param array<string, mixed> $context
     */
    private static function failed(
        LoggerInterface $logger,
        string $eventName,
        string $listener,
        \RuntimeException|CryptoGenException $e,
        array $context,
    ): ListenerFailure {
        $logger->error('Event listener failed', [
            ...$context,
            'event' => $eventName,
            'listener' => $listener,
            'exception' => $e,
        ]);
        return new ListenerFailure($listener, $e);
    }

    /**
     * Throws when a transaction is open, for a caller that will dispatch $eventName after its own
     * write and checks first, so it refuses before writing anything rather than after.
     *
     * @throws \LogicException when a transaction is open on the application connection
     */
    public static function refuseInsideTransaction(string $eventName): void
    {
        if (self::inTransaction()) {
            throw new \LogicException('Listeners are told about work after it commits, not inside a transaction: ' . $eventName);
        }
    }

    /**
     * Whether a transaction is open on the application connection. With no connection yet, as in
     * isolated tests or before globals load, none can be.
     */
    private static function inTransaction(): bool
    {
        $adodb = OEGlobalsBag::getInstance()->get('adodb');
        if (!is_array($adodb) || !isset($adodb['db'])) {
            return false;
        }
        return QueryUtils::isInTransaction();
    }

    /**
     * A listener's name for the log: Class::method, the invokable's class, or the class that
     * defined a closure.
     */
    private static function describe(callable $listener): string
    {
        if (is_array($listener)) {
            [$target, $method] = $listener;
            return (is_object($target) ? $target::class : $target) . '::' . $method;
        }
        if (is_string($listener)) {
            return $listener;
        }
        if ($listener instanceof \Closure) {
            $scope = (new \ReflectionFunction($listener))->getClosureScopeClass();
            return $scope === null ? 'closure' : $scope->getName() . '::{closure}';
        }
        return is_object($listener) ? $listener::class : 'unknown';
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
