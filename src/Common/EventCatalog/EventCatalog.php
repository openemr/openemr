<?php

/**
 * Everything the extractor found: classes, dispatch calls, and listener registrations
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\EventCatalog;

final readonly class EventCatalog
{
    /**
     * Symfony base classes an event class descends from.
     */
    public const EVENT_BASES = [
        \Symfony\Contracts\EventDispatcher\Event::class,
        \Symfony\Component\EventDispatcher\GenericEvent::class,
    ];

    /**
     * The longest parent chain followed before giving up (guards against cycles).
     */
    private const MAX_ANCESTRY = 20;

    /**
     * @param array<string, ClassInfo> $classes     every class parsed, keyed by FQCN
     * @param list<DispatchSite>       $dispatches  every dispatch() call found
     * @param list<ListenerSite>       $listeners   every addListener() call and subscriber key found
     */
    public function __construct(
        public array $classes,
        public array $dispatches,
        public array $listeners,
    ) {
    }

    /**
     * The classes that descend from a Symfony event base class, sorted by FQCN.
     *
     * @return array<string, ClassInfo>
     */
    public function events(): array
    {
        $events = array_filter(
            $this->classes,
            fn(ClassInfo $class): bool => $this->isEvent($class->fqcn),
        );
        ksort($events);
        return $events;
    }

    /**
     * Whether the class, or a class it extends, is a Symfony event base class.
     */
    public function isEvent(string $fqcn): bool
    {
        $current = $fqcn;
        for ($depth = 0; $depth < self::MAX_ANCESTRY; $depth++) {
            if (in_array($current, self::EVENT_BASES, true)) {
                return true;
            }
            $parent = $this->classes[$current]->parent ?? null;
            if ($parent === null) {
                return false;
            }
            $current = $parent;
        }
        return false;
    }

    /**
     * The dispatch() calls that dispatch an event: the object or the name names an
     * event class, or the callee looks like an event dispatcher. This drops
     * unrelated methods that happen to be called dispatch(), such as controllers.
     *
     * @return list<DispatchSite>
     */
    public function eventDispatches(): array
    {
        return array_values(array_filter($this->dispatches, function (DispatchSite $dispatch): bool {
            if ($dispatch->eventClass !== null && $this->isEvent($dispatch->eventClass)) {
                return true;
            }
            $nameClass = $dispatch->name?->className;
            if ($nameClass !== null && $this->isEvent($nameClass)) {
                return true;
            }
            return preg_match('/event|dispatcher/i', $dispatch->callee) === 1;
        }));
    }
}
