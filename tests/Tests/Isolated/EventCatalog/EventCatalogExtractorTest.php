<?php

/**
 * Tests what the event catalog extractor records from PHP source
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\EventCatalog;

use OpenEMR\EventCatalog\DispatchSite;
use OpenEMR\EventCatalog\EventCatalog;
use OpenEMR\EventCatalog\EventCatalogExtractor;
use OpenEMR\EventCatalog\ListenerSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class EventCatalogExtractorTest extends TestCase
{
    private const EVENT_FILE = <<<'PHP'
        <?php
        namespace Acme\Events;

        use Symfony\Contracts\EventDispatcher\Event;

        /**
         * Fired after a widget is saved.
         *
         * @package Acme
         */
        final class WidgetSavedEvent extends Event
        {
            public const EVENT_HANDLE = 'widget.saved';
            public const LIMIT = 3;

            public function __construct(public readonly int $widgetId, private array $data = [])
            {
            }

            /**
             * The saved fields.
             */
            public function getData(): array
            {
                return $this->data;
            }

            private function hidden(): void
            {
            }
        }

        class ChildEvent extends WidgetSavedEvent
        {
        }

        class NotAnEvent
        {
        }
        PHP;

    private const DISPATCH_FILE = <<<'PHP'
        <?php
        namespace Acme\Service;

        use Acme\Events\WidgetSavedEvent;
        use Symfony\Component\EventDispatcher\EventSubscriberInterface;

        class WidgetService implements EventSubscriberInterface
        {
            public function save(): void
            {
                $event = new WidgetSavedEvent(1);
                $this->dispatcher->dispatch($event, WidgetSavedEvent::EVENT_HANDLE);
            }

            public function saveInline(WidgetSavedEvent $passed): void
            {
                $this->dispatcher->dispatch($passed);
                $this->controller->dispatch(['not' => 'an event']);
            }

            public static function getSubscribedEvents(): array
            {
                return [
                    WidgetSavedEvent::EVENT_HANDLE => 'onSaved',
                ];
            }
        }

        $dispatcher->addListener('widget.saved', fn() => null);
        PHP;

    private EventCatalog $catalog;

    /**
     * Extract a catalog from one event file and one file that dispatches and listens to it.
     */
    protected function setUp(): void
    {
        $this->catalog = (new EventCatalogExtractor())->extract([
            'src/Events/WidgetSavedEvent.php' => self::EVENT_FILE,
            'src/Service/WidgetService.php' => self::DISPATCH_FILE,
        ]);
    }

    /**
     * A class counts as an event through any depth of parents; other classes don't.
     */
    public function testEventsFollowTheParentChainToASymfonyBase(): void
    {
        self::assertSame(
            ['Acme\Events\ChildEvent', 'Acme\Events\WidgetSavedEvent'],
            array_keys($this->catalog->events()),
        );
        self::assertFalse($this->catalog->isEvent('Acme\Events\NotAnEvent'));
    }

    /**
     * File, parent, flags, summary, constants, public methods, and promoted public properties are recorded.
     */
    public function testRecordsTheClassSurface(): void
    {
        $event = $this->catalog->events()['Acme\Events\WidgetSavedEvent'];

        self::assertSame('src/Events/WidgetSavedEvent.php', $event->site->file);
        self::assertSame(\Symfony\Contracts\EventDispatcher\Event::class, $event->parent);
        self::assertTrue($event->final);
        self::assertSame('Fired after a widget is saved.', $event->summary);
        self::assertSame(['EVENT_HANDLE' => 'widget.saved', 'LIMIT' => '3'], $event->constants);
        self::assertSame(['int $widgetId'], $event->properties);

        $methods = [];
        foreach ($event->methods as $method) {
            $methods[$method->name] = [$method->signature, $method->summary];
        }
        self::assertSame([
            '__construct' => ['__construct(int $widgetId, array $data = [])', ''],
            'getData' => ['getData(): array', 'The saved fields.'],
        ], $methods);
    }

    /**
     * dispatch($var) resolves through an earlier `new` or a typed parameter, and non-event dispatch() calls are dropped.
     */
    public function testResolvesTheDispatchedClassFromAVariableOrAParameter(): void
    {
        $dispatches = $this->catalog->eventDispatches();

        self::assertCount(2, $dispatches, 'The controller dispatch() call is not an event dispatch.');
        self::assertSame('Acme\Events\WidgetSavedEvent', $dispatches[0]->eventClass);
        self::assertSame('Acme\Events\WidgetSavedEvent::EVENT_HANDLE', $dispatches[0]->name?->constantKey());
        self::assertSame('Acme\Service\WidgetService::save', $dispatches[0]->site->scope);
        self::assertSame(12, $dispatches[0]->site->line);

        self::assertSame('Acme\Events\WidgetSavedEvent', $dispatches[1]->eventClass);
        self::assertNull($dispatches[1]->name, 'A dispatch with no name uses the class name.');
    }

    /**
     * Both addListener() calls and getSubscribedEvents() keys are recorded as listeners.
     */
    public function testRecordsAddListenerCallsAndSubscriberKeys(): void
    {
        $names = array_map(
            static fn(ListenerSite $listener): array => [$listener->name->expression, $listener->site->scope],
            $this->catalog->listeners,
        );

        self::assertSame([
            ['Acme\Events\WidgetSavedEvent::EVENT_HANDLE', 'Acme\Service\WidgetService::getSubscribedEvents'],
            ["'widget.saved'", '(file scope)'],
        ], $names);
    }

    /**
     * A reassigned variable forgets its class, and named arguments bind by name.
     */
    public function testReassignmentAndNamedArguments(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Events/WidgetSavedEvent.php' => self::EVENT_FILE,
            'src/Service/Other.php' => <<<'PHP'
                <?php
                use Acme\Events\WidgetSavedEvent;

                function run($dispatcher): void
                {
                    $event = new WidgetSavedEvent(1);
                    $event = make();
                    $dispatcher->dispatch($event, 'x');
                    $dispatcher->dispatch(eventName: WidgetSavedEvent::EVENT_HANDLE, event: new WidgetSavedEvent(2));
                    $dispatcher->addListener(listener: fn() => null, eventName: 'widget.saved');
                    $kept = new WidgetSavedEvent(3);
                    $kept = $dispatcher->dispatch($kept);
                }
                PHP,
        ]);

        self::assertCount(3, $catalog->dispatches);
        self::assertNull($catalog->dispatches[0]->eventClass, 'make() could return anything.');
        self::assertSame('Acme\Events\WidgetSavedEvent', $catalog->dispatches[1]->eventClass);
        self::assertSame('Acme\Events\WidgetSavedEvent::EVENT_HANDLE', $catalog->dispatches[1]->name?->constantKey());
        self::assertSame('Acme\Events\WidgetSavedEvent', $catalog->dispatches[2]->eventClass, 'The value is read before the variable is reassigned.');
        self::assertSame('widget.saved', $catalog->listeners[0]->name->literal);
    }

    /**
     * A call to FailOpenEventDispatch::dispatch() counts as a dispatch where it is called,
     * and the helper's own forwarding dispatch() call is not listed.
     */
    public function testADispatchWrapperCallIsTheDispatch(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Events/WidgetSavedEvent.php' => self::EVENT_FILE,
            'src/Events/FailOpenEventDispatch.php' => <<<'PHP'
                <?php
                namespace OpenEMR\Events;

                final class FailOpenEventDispatch
                {
                    public static function dispatch($dispatcher, $logger, object $event, string $eventName): bool
                    {
                        $dispatcher->dispatch($event, $eventName);
                        return true;
                    }
                }
                PHP,
            'src/Service/Notifier.php' => <<<'PHP'
                <?php
                use Acme\Events\WidgetSavedEvent;
                use OpenEMR\Events\FailOpenEventDispatch;

                function notify($dispatcher, $logger): void
                {
                    $event = new WidgetSavedEvent(1);
                    FailOpenEventDispatch::dispatch($dispatcher, $logger, $event, WidgetSavedEvent::EVENT_HANDLE);
                }
                PHP,
        ]);

        self::assertCount(1, $catalog->dispatches);
        self::assertSame('src/Service/Notifier.php', $catalog->dispatches[0]->site->file);
        self::assertSame('Acme\Events\WidgetSavedEvent', $catalog->dispatches[0]->eventClass);
        self::assertSame('Acme\Events\WidgetSavedEvent::EVENT_HANDLE', $catalog->dispatches[0]->name?->constantKey());
    }

    /**
     * `new Foo()` and `new self()` give the exact class; `new static()` and a parameter type
     * give only a bound, since a subclass can be what arrives.
     */
    public function testRecordsWhetherTheDispatchedClassIsExact(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Events/WidgetSavedEvent.php' => self::EVENT_FILE,
            'src/Events/Fire.php' => <<<'PHP'
                <?php
                namespace Acme\Events;

                class FireEvent extends WidgetSavedEvent
                {
                    public function fire($dispatcher, WidgetSavedEvent $given): void
                    {
                        $dispatcher->dispatch(new WidgetSavedEvent(1), 'a');
                        $dispatcher->dispatch(new self(2), 'b');
                        $made = new static(3);
                        $dispatcher->dispatch($made, 'c');
                        $dispatcher->dispatch($given, 'd');
                    }
                }
                PHP,
        ]);

        $exact = array_map(static fn(DispatchSite $dispatch): bool => $dispatch->exactClass, $catalog->dispatches);
        self::assertSame([true, true, false, false], $exact);
    }

    /**
     * Keys added to a returned map variable, including under a condition, are subscriber keys;
     * an unconditional replacement drops the keys before it.
     */
    public function testSubscriberMapBuiltInAVariable(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/Subscriber.php' => <<<'PHP'
            <?php
            use Acme\Events\WidgetSavedEvent;

            class Subscriber
            {
                public static function getSubscribedEvents(): array
                {
                    $events = ['replaced.event' => 'x'];
                    $events = ['first.event' => 'a'];
                    if (flag()) {
                        $events = ['maybe.event' => 'm'];
                    }
                    if (flag()) {
                        $events[WidgetSavedEvent::EVENT_HANDLE] = 'b';
                    }
                    $other['ignored'] = 'c';
                    return $events;
                }
            }
            PHP]);

        self::assertSame(
            ["'first.event'", "'maybe.event'", 'Acme\Events\WidgetSavedEvent::EVENT_HANDLE'],
            array_map(static fn(ListenerSite $listener): string => $listener->name->expression, $catalog->listeners),
        );
    }

    /**
     * dispatch() returns its event, closures see what they import, and every other
     * kind of write to a variable forgets its class.
     */
    public function testVariableTrackingThroughReturnsClosuresAndOtherWrites(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Events/WidgetSavedEvent.php' => self::EVENT_FILE,
            'src/Service/Tracking.php' => <<<'PHP'
                <?php
                use Acme\Events\WidgetSavedEvent;

                function run($dispatcher, array $list, $other): void
                {
                    $e = new WidgetSavedEvent(1);
                    $e = $dispatcher->dispatch($e, 'foo.pre');
                    $dispatcher->dispatch($e, 'foo.post');
                    $arrow = fn() => $dispatcher->dispatch($e, 'arrow');
                    $shadow = fn($e) => $dispatcher->dispatch($e, 'arrow.param');
                    $closure = function () use ($e, $dispatcher) {
                        $dispatcher->dispatch($e, 'closure');
                    };
                    $bare = function () use ($dispatcher) {
                        $dispatcher->dispatch($e, 'not.imported');
                    };
                    $a = new WidgetSavedEvent(2);
                    foreach (items($dispatcher->dispatch($a, 'iterable')) as $a) {
                        $dispatcher->dispatch($a, 'foreach');
                    }
                    $b = new WidgetSavedEvent(3);
                    [$b] = $list;
                    $dispatcher->dispatch($b, 'destructured');
                    $c = new WidgetSavedEvent(4);
                    $c = &$other;
                    $dispatcher->dispatch($c, 'by.reference');
                    $d = new WidgetSavedEvent(5);
                    try {
                        thing();
                    } catch (\RuntimeException $d) {
                        $dispatcher->dispatch($d, 'caught');
                    }
                    $f = new WidgetSavedEvent(6);
                    unset($f);
                    $dispatcher->dispatch($f, 'unset');
                }
                PHP,
        ]);

        $classes = [];
        foreach ($catalog->dispatches as $dispatch) {
            $classes[$dispatch->name->literal ?? ''] = $dispatch->eventClass;
        }
        self::assertSame([
            'foo.pre' => 'Acme\Events\WidgetSavedEvent',
            'foo.post' => 'Acme\Events\WidgetSavedEvent',
            'arrow' => 'Acme\Events\WidgetSavedEvent',
            'arrow.param' => null,
            'closure' => 'Acme\Events\WidgetSavedEvent',
            'not.imported' => null,
            'iterable' => 'Acme\Events\WidgetSavedEvent',
            'foreach' => null,
            'destructured' => null,
            'by.reference' => null,
            'caught' => 'RuntimeException',
            'unset' => null,
        ], $classes);
    }

    /**
     * Nullable and `|null` parameter types and `parent::` resolve to a class; a union of
     * classes, private constants, and dispatch() on a known non-dispatcher object do not count.
     */
    public function testParameterTypesParentAndNonDispatchers(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Events/WidgetSavedEvent.php' => self::EVENT_FILE,
            'src/Service/Types.php' => <<<'PHP'
                <?php
                namespace Acme\Service;

                use Acme\Events\WidgetSavedEvent;
                use Acme\Events\ChildEvent;

                class Base extends \Symfony\Contracts\EventDispatcher\Event
                {
                    public const EVENT_BASE = 'base.event';
                    private const EVENT_HIDDEN = 'hidden.event';
                }

                class Types extends Base
                {
                    public function run($dispatcher, ?WidgetSavedEvent $a, ChildEvent|null $b, WidgetSavedEvent|ChildEvent $c): void
                    {
                        $dispatcher->dispatch($a, 'nullable');
                        $dispatcher->dispatch($b, 'or.null');
                        $dispatcher->dispatch($c, 'union');
                        $dispatcher->dispatch(new Base(), parent::EVENT_BASE);
                        $router = new \Acme\RouteHandler();
                        $router->dispatch($a, 'route');
                    }
                }
                PHP,
        ]);

        $classes = [];
        foreach ($catalog->dispatches as $dispatch) {
            $classes[$dispatch->name->literal ?? $dispatch->name->expression ?? ''] = $dispatch->eventClass;
        }
        self::assertSame([
            'nullable' => 'Acme\Events\WidgetSavedEvent',
            'or.null' => 'Acme\Events\ChildEvent',
            'union' => null,
            'Acme\Service\Base::EVENT_BASE' => 'Acme\Service\Base',
        ], $classes);
        self::assertSame(['EVENT_BASE' => 'base.event'], $catalog->events()['Acme\Service\Base']->constants);
    }

    /**
     * Nested keys, `+=`, and array_merge() add subscriber keys; array_merge() without
     * the map itself replaces them.
     */
    public function testOtherWaysToBuildASubscriberMap(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/MergeSubscriber.php' => <<<'PHP'
            <?php
            class MergeSubscriber
            {
                public static function getSubscribedEvents(): array
                {
                    $events = ['dropped.event' => 'x'];
                    $events = array_merge(['base.event' => 'a'], ['merged.event' => 'b']);
                    $events[self::NESTED][] = ['onNested', 10];
                    $events += ['plus.event' => 'c'];
                    $events = array_merge($events, ['kept.event' => 'd']);
                    return $events;
                }
            }
            PHP]);

        self::assertSame(
            ["'base.event'", "'merged.event'", 'MergeSubscriber::NESTED', "'plus.event'", "'kept.event'"],
            array_map(static fn(ListenerSite $listener): string => $listener->name->expression, $catalog->listeners),
        );
    }

    /**
     * Keys an early return hands back still count when the map is replaced after it.
     */
    public function testSubscriberMapWithAnEarlyReturn(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/EarlySubscriber.php' => <<<'PHP'
            <?php
            class EarlySubscriber
            {
                public static function getSubscribedEvents(): array
                {
                    if (flag()) {
                        $events = ['early.event' => 'a'];
                        return $events;
                    }
                    $events = ['late.event' => 'b'];
                    return $events;
                }
            }
            PHP]);

        self::assertSame(
            ["'early.event'", "'late.event'"],
            array_map(static fn(ListenerSite $listener): string => $listener->name->expression, $catalog->listeners),
        );
    }

    /**
     * An intermediate parent whose file mentions neither "Event" nor "dispatch" still links the chain.
     */
    public function testAnIntermediateParentWithoutTheWordEvent(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Signal.php' => "<?php\nnamespace Acme;\nclass Signal extends \\Symfony\\Component\\EventDispatcher\\GenericEvent {}\n",
            'src/Notice.php' => "<?php\nnamespace Acme;\nclass Notice extends Signal {}\n",
            'src/Saved.php' => "<?php\nnamespace Acme;\nclass Saved extends Notice {}\n",
        ]);

        self::assertSame(['Acme\Notice', 'Acme\Saved', 'Acme\Signal'], array_keys($catalog->events()));
    }

    /**
     * Reference and variadic parameters keep their markers in the signature.
     */
    public function testReferenceParametersKeepTheirMarker(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/RefEvent.php' => <<<'PHP'
            <?php
            class RefEvent extends \Symfony\Contracts\EventDispatcher\Event
            {
                public function change(array &$data, string &...$more): void
                {
                }
            }
            PHP]);

        self::assertSame('change(array &$data, string &...$more): void', $catalog->events()['RefEvent']->methods[0]->signature);
    }

    /**
     * A variable assigned in a branch that may not run, or in a loop, holds only what
     * every path agrees on; inside the branch, its own assignment still counts.
     */
    public function testAssignmentsInBranchesAndLoops(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Events/WidgetSavedEvent.php' => self::EVENT_FILE,
            'src/Fire.php' => <<<'PHP'
                <?php
                use Acme\Events\WidgetSavedEvent;
                use Acme\Events\ChildEvent;

                function fire($dispatcher, $x, array $items): void
                {
                    $e = new WidgetSavedEvent(1);
                    if ($x) {
                        $e = new ChildEvent(2);
                        $dispatcher->dispatch($e, 'inside-if');
                    } elseif ($x === 0) {
                        $dispatcher->dispatch($e, 'elseif-sees-before-if');
                    }
                    $dispatcher->dispatch($e, 'after-if');

                    $same = new WidgetSavedEvent(3);
                    if ($x) {
                        $same = new WidgetSavedEvent(4);
                    } else {
                        $same = new WidgetSavedEvent(5);
                    }
                    $dispatcher->dispatch($same, 'same-class-both-ways');

                    $loop = new WidgetSavedEvent(6);
                    foreach ($items as $item) {
                        $dispatcher->dispatch($loop, 'top-of-loop');
                        $loop = new ChildEvent(7);
                    }

                    $maybe = new WidgetSavedEvent(8);
                    $maybe ??= new ChildEvent(9);
                    $dispatcher->dispatch($maybe, 'after-coalesce-assign');
                    $short = $x && ($made = new ChildEvent(10));
                    $dispatcher->dispatch($made, 'after-short-circuit');

                    $c = new WidgetSavedEvent(11);
                    if (accept($c = new ChildEvent(12))) {
                        $c = new WidgetSavedEvent(13);
                    } elseif ($x && ($d = 1) || ($c = new WidgetSavedEvent(14)) === null) {
                        $dispatcher->dispatch($c, 'elseif-after-if-condition');
                    } elseif ($c = new WidgetSavedEvent(15)) {
                        $dispatcher->dispatch($c, 'elseif-own-condition');
                    } else {
                        $dispatcher->dispatch($c, 'else-after-every-condition');
                    }
                    $dispatcher->dispatch($c, 'after-if-with-conditions');
                }
                PHP,
        ]);

        $seen = [];
        foreach ($catalog->dispatches as $dispatch) {
            $seen[$dispatch->name->literal ?? '?'] = [$dispatch->eventClass, $dispatch->exactClass];
        }
        self::assertSame([
            'inside-if' => ['Acme\Events\ChildEvent', true],
            'elseif-sees-before-if' => ['Acme\Events\WidgetSavedEvent', true],
            'after-if' => [null, false],
            'same-class-both-ways' => ['Acme\Events\WidgetSavedEvent', true],
            'top-of-loop' => [null, false],
            'after-coalesce-assign' => [null, false],
            'after-short-circuit' => [null, false],
            'elseif-after-if-condition' => [null, false],
            'elseif-own-condition' => ['Acme\\Events\\WidgetSavedEvent', true],
            'else-after-every-condition' => ['Acme\\Events\\WidgetSavedEvent', true],
            // The first elseif's body leaves either class behind.
            'after-if-with-conditions' => [null, false],
        ], $seen);
    }

    /**
     * An event class gets the public constants of the interfaces it implements (and the
     * ones those extend) and of the traits it uses; its own constant wins a clash.
     */
    public function testConstantsFromInterfacesAndTraits(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/Events/Named.php' => <<<'PHP'
            <?php
            namespace Acme\Events;

            use Symfony\Contracts\EventDispatcher\Event;

            interface BaseNames
            {
                const EVENT_BASE = 'acme.base';
            }

            interface Names extends BaseNames
            {
                public const EVENT_ONE = 'acme.one';
                public const EVENT_OWN = 'from.interface';
            }

            trait MoreNames
            {
                public const EVENT_TWO = 'acme.two';
                private const HIDDEN = 'acme.hidden';
            }

            class NamedEvent extends Event implements Names, \Vendor\Unparsed
            {
                use MoreNames;

                public const EVENT_OWN = 'acme.own';
            }
            PHP]);

        self::assertSame(
            ['EVENT_OWN' => 'acme.own', 'EVENT_ONE' => 'acme.one', 'EVENT_BASE' => 'acme.base', 'EVENT_TWO' => 'acme.two'],
            $catalog->events()['Acme\Events\NamedEvent']->constants,
        );
        self::assertArrayNotHasKey('Acme\Events\Names', $catalog->events(), 'an interface is not an event class');
    }

    /**
     * A class declared in two files is reported; the file read last is kept.
     */
    public function testReportsAClassDeclaredTwice(): void
    {
        $extractor = new EventCatalogExtractor();
        $catalog = $extractor->extract([
            'a.php' => '<?php namespace Acme; class Twice {}',
            'b.php' => '<?php namespace Acme; class Twice {} class Once {}',
        ]);

        self::assertSame([['fqcn' => 'Acme\Twice', 'kept' => 'b.php', 'dropped' => 'a.php']], $extractor->duplicates());
        self::assertSame('b.php', $catalog->classes['Acme\Twice']->site->file);
        $extractor->extract(['c.php' => '<?php class Fresh {}']);
        self::assertSame([], $extractor->duplicates(), 'each extract() starts a new report');
    }

    /**
     * A file with a syntax error is skipped and reported, not fatal.
     */
    public function testSkipsFilesThatDoNotParse(): void
    {
        $extractor = new EventCatalogExtractor();
        $catalog = $extractor->extract(['broken.php' => '<?php class Event {']);

        self::assertSame([], $catalog->classes);
        self::assertSame(['broken.php'], $extractor->skipped());
    }

    /**
     * Only PHP files outside the excluded trees are scanned.
     */
    #[DataProvider('pathProvider')]
    public function testWantsPath(string $path, bool $expected): void
    {
        self::assertSame($expected, EventCatalogExtractor::wantsPath($path));
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function pathProvider(): array
    {
        return [
            'core class' => ['src/Events/Foo.php', true],
            'legacy script' => ['interface/main/main.php', true],
            'not php' => ['src/Events/Foo.js', false],
            'vendor' => ['vendor/symfony/Foo.php', false],
            'tests' => ['tests/Tests/FooTest.php', false],
            'module tests' => ['interface/modules/custom_modules/oe-module-acme/tests/Unit/FooTest.php', false],
            'module source' => ['interface/modules/custom_modules/oe-module-acme/src/Bootstrap.php', true],
            'dev tools' => ['tools/event-catalog/src/Foo.php', false],
            'PHPStan baseline' => ['.phpstan/baseline/argument.type.php', false],
            'generated FHIR model' => ['src/FHIR/R4/FHIRResource/Foo.php', false],
        ];
    }
}
