<?php

/**
 * Tests the Markdown the event catalog renderer produces, and how notes are read
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\EventCatalog;

use OpenEMR\EventCatalog\CatalogNotes;
use OpenEMR\EventCatalog\EventCatalogExtractor;
use OpenEMR\EventCatalog\MarkdownCatalogRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class MarkdownCatalogRendererTest extends TestCase
{
    private const SOURCE = <<<'PHP'
        <?php
        namespace OpenEMR\Events\Widget;

        use Symfony\Contracts\EventDispatcher\Event;

        class WidgetEvent extends Event
        {
            public const EVENT_SAVED = 'widget.saved';
            public const EVENT_UNUSED = 'widget.unused';

            public function getId(): int
            {
                return 1;
            }
        }

        function save($dispatcher): void
        {
            $dispatcher->dispatch(new WidgetEvent(), WidgetEvent::EVENT_SAVED);
        }
        PHP;

    private const MODULE_LISTENER = <<<'PHP'
        <?php
        use OpenEMR\Events\Widget\WidgetEvent;

        $eventDispatcher->addListener(WidgetEvent::EVENT_SAVED, fn() => null);
        PHP;

    /**
     * The statistics count names by where they fire, and the area index lists each name's sites.
     */
    public function testRendersStatisticsAndAreaIndex(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/save.php' => self::SOURCE,
            'interface/modules/custom_modules/acme/openemr.bootstrap.php' => self::MODULE_LISTENER,
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString("## Statistics\n", $markdown);
        self::assertStringContainsString('| Event classes | 1 |', $markdown);
        self::assertStringContainsString('| Event names (constants) | 2 |', $markdown);
        self::assertStringContainsString('| … dispatched by core | 1 |', $markdown);
        self::assertStringContainsString('| … not dispatched anywhere in the tree | 1 |', $markdown);
        self::assertStringContainsString('| Dispatch sites in core | 1 |', $markdown);
        self::assertStringContainsString('| Listeners in in-tree modules | 1 |', $markdown);
        self::assertStringContainsString('<details><summary><b>Widget</b> (2)</summary>', $markdown);
        self::assertStringContainsString('| `widget.saved` | [`Widget\WidgetEvent::EVENT_SAVED`](#widgetwidgetevent) | [`src/Widget/save.php:19`](../../src/Widget/save.php#L19) `save()` |', $markdown);
        self::assertLessThan(strpos($markdown, '## Index by event name'), strpos($markdown, '## Index by area'));
    }

    /**
     * Problems found lists names nothing dispatches, names dispatched with another
     * object than their class, and problems from the notes file.
     */
    public function testListsProblemsFound(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'src/Widget/generic.php' => <<<'PHP'
                <?php
                use OpenEMR\Events\Widget\WidgetEvent;
                use Symfony\Component\EventDispatcher\GenericEvent;

                $dispatcher->dispatch(new GenericEvent(), WidgetEvent::EVENT_SAVED);
                PHP,
            'interface/modules/custom_modules/acme/openemr.bootstrap.php' => <<<'PHP'
                <?php
                use OpenEMR\Events\Widget\WidgetEvent;

                $eventDispatcher->addListener(WidgetEvent::EVENT_UNUSED, fn() => null);
                PHP,
        ]);
        $notes = new CatalogNotes(problems: ['OpenEMR\Events\Widget\WidgetEvent' => 'Shared by every widget.']);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, $notes);

        self::assertStringContainsString("## Problems found\n", $markdown);
        self::assertStringContainsString("**Event names nothing in the tree dispatches** (1)\n\n- `widget.unused` ([`Widget\\WidgetEvent::EVENT_UNUSED`](#widgetwidgetevent)), though an in-tree listener waits for it\n", $markdown);
        self::assertStringContainsString('- `widget.saved` ([`Widget\\WidgetEvent::EVENT_SAVED`](#widgetwidgetevent)) is dispatched as `Symfony\\Component\\EventDispatcher\\GenericEvent` at [`src/Widget/generic.php:5`]', $markdown);
        self::assertStringNotContainsString('dispatched as `Widget\\WidgetEvent`', $markdown, 'The declaring class is not a problem.');
        self::assertStringContainsString('- [`Widget\\WidgetEvent`](#widgetwidgetevent): Shared by every widget.', $markdown);
    }

    /**
     * A parameter typed to a parent class may hold the subclass that declares the name,
     * so it is not reported as dispatched with the wrong class.
     */
    public function testAParentParameterTypeIsNotAWrongClass(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'src/Widget/ChildEvent.php' => <<<'PHP'
                <?php
                namespace OpenEMR\Events\Widget;

                class ChildEvent extends WidgetEvent
                {
                    public const EVENT_CHILD = 'widget.child';
                }

                function fire($dispatcher, WidgetEvent $event): void
                {
                    $dispatcher->dispatch($event, ChildEvent::EVENT_CHILD);
                }
                PHP,
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString('| `widget.child` | [`Widget\ChildEvent::EVENT_CHILD`](#widgetchildevent) | 1 site |', $markdown);
        self::assertStringNotContainsString('is dispatched as', $markdown);
    }

    /**
     * A `new` of the parent class is exactly that class, so dispatching it under a name
     * the subclass declares is still reported.
     */
    public function testAnExactParentInstanceIsAWrongClass(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'src/Widget/ChildEvent.php' => <<<'PHP'
                <?php
                namespace OpenEMR\Events\Widget;

                class ChildEvent extends WidgetEvent
                {
                    public const EVENT_CHILD = 'widget.child';
                }

                function fire($dispatcher): void
                {
                    $event = new WidgetEvent();
                    $dispatcher->dispatch($event, ChildEvent::EVENT_CHILD);
                }
                PHP,
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString('- `widget.child` ([`Widget\\ChildEvent::EVENT_CHILD`](#widgetchildevent)) is dispatched as `Widget\\WidgetEvent`', $markdown);
    }

    /**
     * The index, the class section, its note, dispatch table, API, and module listeners all render.
     */
    public function testRendersIndexSectionApiAndListeners(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/save.php' => self::SOURCE,
            'interface/modules/custom_modules/acme/openemr.bootstrap.php' => self::MODULE_LISTENER,
        ]);
        $notes = new CatalogNotes(['OpenEMR\Events\Widget\WidgetEvent' => 'Check the id first.']);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, $notes);

        self::assertStringContainsString('| `widget.saved` | [`Widget\WidgetEvent::EVENT_SAVED`](#widgetwidgetevent) | 1 site |', $markdown);
        self::assertStringContainsString('| `widget.unused` | [`Widget\WidgetEvent::EVENT_UNUSED`](#widgetwidgetevent) | **not by core** |', $markdown);
        self::assertStringContainsString("## Widget\n\n### Widget\\\\WidgetEvent", $markdown);
        self::assertStringContainsString('**Note:** Check the id first.', $markdown);
        self::assertStringContainsString('| `EVENT_SAVED` | `widget.saved` | [`src/Widget/save.php:19`](../../src/Widget/save.php#L19) `save()` |', $markdown);
        self::assertStringContainsString('| `EVENT_UNUSED` | `widget.unused` | _not dispatched by core_ |', $markdown);
        self::assertStringContainsString('- `getId(): int`', $markdown);
        self::assertStringContainsString('In-tree module examples: `EVENT_SAVED` → [`interface/modules/custom_modules/acme/openemr.bootstrap.php:4`]', $markdown);
        self::assertStringNotContainsString('Core listeners:', $markdown);
        self::assertStringEndsWith(")\n", $markdown, 'one trailing newline, as end-of-file-fixer wants');
    }

    /**
     * A `dispatched` label from the notes replaces "not by core" in the index and the table.
     */
    public function testADispatchedLabelReplacesNotByCore(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/Widget/save.php' => self::SOURCE]);
        $notes = new CatalogNotes([], ['OpenEMR\Events\Widget\WidgetEvent' => 'from Twig']);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, $notes);

        self::assertStringContainsString('| `widget.unused` | [`Widget\WidgetEvent::EVENT_UNUSED`](#widgetwidgetevent) | from Twig |', $markdown);
        self::assertStringContainsString('| `EVENT_UNUSED` | `widget.unused` | see note |', $markdown);
    }

    /**
     * Literal event names count as the constant they spell, for dispatches and listeners alike.
     */
    public function testLiteralNamesMatchTheirConstant(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'src/Widget/literal.php' => <<<'PHP'
                <?php
                use OpenEMR\Events\Widget\WidgetEvent;

                $dispatcher->dispatch(new WidgetEvent(), 'widget.unused');
                $dispatcher->addListener('widget.saved', fn() => null);
                PHP,
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString('| `widget.unused` | [`Widget\WidgetEvent::EVENT_UNUSED`](#widgetwidgetevent) | 1 site |', $markdown);
        self::assertStringNotContainsString("| — | `'widget.unused'` |", $markdown);
        self::assertStringContainsString('Core listeners: `EVENT_SAVED` → [`src/Widget/literal.php:5`]', $markdown);
    }

    /**
     * A child event links to the listener API it inherits from a parent event.
     */
    public function testLinksTheInheritedListenerApi(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'src/Widget/ChildEvent.php' => "<?php\nnamespace OpenEMR\\Events\\Widget;\nclass ChildEvent extends WidgetEvent {}\n",
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString('Also has the listener API of [`Widget\WidgetEvent`](#widgetwidgetevent).', $markdown);
    }

    /**
     * A name dispatched only from a module is not counted as core, and its site is marked.
     */
    public function testModuleOnlyDispatchesAreNotCountedAsCore(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'interface/modules/custom_modules/acme/fire.php' => <<<'PHP'
                <?php
                use OpenEMR\Events\Widget\WidgetEvent;

                $dispatcher->dispatch(new WidgetEvent(), WidgetEvent::EVENT_UNUSED);
                PHP,
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString('| `widget.unused` | [`Widget\WidgetEvent::EVENT_UNUSED`](#widgetwidgetevent) | **not by core** (in-tree module only) |', $markdown);
        self::assertStringContainsString('`(file scope)` _(module)_ |', $markdown);
    }

    /**
     * A string name that no constant spells, such as a GenericEvent's, gets its own table,
     * and so does a run-time name for an object no class section covers.
     */
    public function testListsNamesWithNoConstant(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'src/Widget/generic.php' => <<<'PHP'
                <?php
                use Symfony\Component\EventDispatcher\GenericEvent;

                $dispatcher->dispatch(new GenericEvent(), 'widget.generic');
                $dispatcher->dispatch(new \OpenEMR\Events\Widget\WidgetEvent(), 'widget.extra');
                $dispatcher->dispatch(new GenericEvent(), $eventName);
                PHP,
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString("## Event names with no constant\n", $markdown);
        self::assertStringContainsString('| `widget.generic` | `Symfony\Component\EventDispatcher\GenericEvent` | [`src/Widget/generic.php:4`]', $markdown);
        self::assertStringContainsString('| `widget.extra` | `Widget\WidgetEvent` | [`src/Widget/generic.php:5`]', $markdown);
        self::assertStringContainsString("| — | `'widget.extra'` | [`src/Widget/generic.php:5`]", $markdown, 'The class section keeps its row.');
        self::assertStringContainsString('| `$eventName` | `Symfony\Component\EventDispatcher\GenericEvent` | [`src/Widget/generic.php:6`]', $markdown, 'A run-time name is listed too.');
    }

    /**
     * A string name that several constants spell counts as dispatched for each of them,
     * and a payload class that doesn't declare the name keeps its own row.
     */
    public function testAnAmbiguousNameCountsForEveryConstant(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'src/Widget/OtherEvent.php' => <<<'PHP'
                <?php
                namespace OpenEMR\Events\Widget;

                class OtherEvent extends \Symfony\Contracts\EventDispatcher\Event
                {
                    public const EVENT_ALSO = 'widget.unused';
                }
                PHP,
            'src/Widget/generic.php' => "<?php\n\$dispatcher->dispatch(new \\Symfony\\Component\\EventDispatcher\\GenericEvent(), 'widget.unused');\n",
            'src/Widget/other.php' => "<?php\n\$dispatcher->dispatch(new \\OpenEMR\\Events\\Widget\\OtherEvent(), 'widget.saved');\n",
            'src/Widget/constant.php' => "<?php\n\$dispatcher->dispatch(new \\OpenEMR\\Events\\Widget\\OtherEvent(), \\OpenEMR\\Events\\Widget\\WidgetEvent::EVENT_SAVED);\n",
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString('| `widget.unused` | [`Widget\OtherEvent::EVENT_ALSO`](#widgetotherevent) | 1 site |', $markdown);
        self::assertStringContainsString('| `widget.unused` | [`Widget\WidgetEvent::EVENT_UNUSED`](#widgetwidgetevent) | 1 site |', $markdown);
        self::assertStringNotContainsString('## Event names with no constant', $markdown);
        self::assertStringContainsString('| `widget.saved` | [`Widget\WidgetEvent::EVENT_SAVED`](#widgetwidgetevent) | 3 sites |', $markdown);
        self::assertStringContainsString("| — | `'widget.saved'` | [`src/Widget/other.php:2`]", $markdown, 'The payload class keeps its row.');
        self::assertStringContainsString('| — | `OpenEMR\Events\Widget\WidgetEvent::EVENT_SAVED` | [`src/Widget/constant.php:2`]', $markdown, 'Also when the name is a constant.');
    }

    /**
     * A constant used through a child class is filed under the class that declares it.
     */
    public function testInheritedConstantsResolveToTheDeclaringClass(): void
    {
        $catalog = (new EventCatalogExtractor())->extract([
            'src/Widget/WidgetEvent.php' => self::SOURCE,
            'src/Widget/ChildEvent.php' => <<<'PHP'
                <?php
                namespace OpenEMR\Events\Widget;

                class ChildEvent extends WidgetEvent {}

                $dispatcher->dispatch(new ChildEvent(), ChildEvent::EVENT_UNUSED);
                $dispatcher->addListener(ChildEvent::EVENT_UNUSED, fn() => null);
                PHP,
        ]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString('| `widget.unused` | [`Widget\WidgetEvent::EVENT_UNUSED`](#widgetwidgetevent) | 1 site |', $markdown);
        self::assertStringContainsString('Core listeners: `EVENT_UNUSED` → [`src/Widget/ChildEvent.php:7`]', $markdown);
        self::assertStringNotContainsString('| — | `EVENT_UNUSED` |', $markdown);
    }

    /**
     * The link prefix and guide link given to the renderer are used for every link.
     */
    public function testUsesTheGivenLinkPrefixAndGuideLink(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/Widget/save.php' => self::SOURCE]);

        $markdown = (new MarkdownCatalogRenderer('', 'docs/events/README.md'))->render($catalog, new CatalogNotes());

        self::assertStringContainsString('[`src/Widget/save.php:19`](src/Widget/save.php#L19)', $markdown);
        self::assertStringContainsString('See [README.md](docs/events/README.md)', $markdown);
    }

    /**
     * Notes are trimmed, empty notes are dropped, and a null file means no notes.
     */
    public function testNotesFromArray(): void
    {
        $notes = CatalogNotes::fromArray([
            'A\B' => ['note' => "  Spaced.\n", 'dispatched' => 'Twig', 'problem' => " Broken.\n"],
            'C\D' => ['note' => '', 'problem' => ''],
        ]);

        self::assertSame(['A\B' => 'Spaced.'], $notes->notes);
        self::assertSame(['A\B' => 'Twig'], $notes->dispatched);
        self::assertSame(['A\B' => 'Broken.'], $notes->problems);
        self::assertSame([], CatalogNotes::fromArray(null)->notes);
    }

    /**
     * A notes file that isn't keyed by class name is rejected.
     */
    public function testNotesRejectAList(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        CatalogNotes::fromArray(['just a string']);
    }

    /**
     * A typo in a note's key is rejected rather than dropped.
     */
    public function testNotesRejectAnUnknownKey(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('unknown key(s) dispatch');
        CatalogNotes::fromArray(['A\B' => ['note' => 'Fine.', 'dispatch' => 'Twig']]);
    }

    /**
     * A note, label, or problem for a class that isn't an event class in the catalog is reported.
     */
    public function testNotesForClassesNotInTheCatalog(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/Widget/save.php' => self::SOURCE]);
        $notes = new CatalogNotes(
            ['OpenEMR\Events\Widget\WidgetEvent' => 'Fine.', 'OpenEMR\Events\Widget\WidgetEvnt' => 'Typo.'],
            ['OpenEMR\Events\Gone' => 'Twig'],
            ['OpenEMR\Events\Widget\WidgetEvnt' => 'Typo again.'],
        );

        self::assertSame(['OpenEMR\Events\Gone', 'OpenEMR\Events\Widget\WidgetEvnt'], $notes->unmatched($catalog));
    }

    /**
     * Property types in the listener API are shortened like method signatures.
     */
    public function testShortensPropertyTypes(): void
    {
        $catalog = (new EventCatalogExtractor())->extract(['src/Events/Widget/Typed.php' => <<<'PHP'
            <?php
            namespace OpenEMR\Events\Widget;

            use OpenEMR\Services\WidgetService;
            use Symfony\Contracts\EventDispatcher\Event;

            class TypedEvent extends Event
            {
                public ?WidgetService $service = null;

                public function service(): ?WidgetService
                {
                    return $this->service;
                }
            }
            PHP]);

        $markdown = (new MarkdownCatalogRenderer())->render($catalog, new CatalogNotes());

        self::assertStringContainsString('- property `?Services\WidgetService $service`', $markdown);
        self::assertStringContainsString('- `service(): ?Services\WidgetService`', $markdown);
    }

    /**
     * docs/events/catalog-notes.yaml stays valid.
     */
    public function testTheCommittedNotesFileParses(): void
    {
        $notes = CatalogNotes::fromFile(dirname(__DIR__, 4) . '/docs/events/catalog-notes.yaml');

        self::assertArrayHasKey(\OpenEMR\Events\Services\ServiceSaveEvent::class, $notes->notes);
    }
}
