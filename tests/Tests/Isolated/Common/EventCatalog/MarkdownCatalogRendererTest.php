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

namespace OpenEMR\Tests\Isolated\Common\EventCatalog;

use OpenEMR\Common\EventCatalog\CatalogNotes;
use OpenEMR\Common\EventCatalog\EventCatalogExtractor;
use OpenEMR\Common\EventCatalog\MarkdownCatalogRenderer;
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
     * Notes are trimmed, empty notes are dropped, and a null file means no notes.
     */
    public function testNotesFromArray(): void
    {
        $notes = CatalogNotes::fromArray([
            'A\B' => ['note' => "  Spaced.\n", 'dispatched' => 'Twig'],
            'C\D' => ['note' => ''],
        ]);

        self::assertSame(['A\B' => 'Spaced.'], $notes->notes);
        self::assertSame(['A\B' => 'Twig'], $notes->dispatched);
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
     * docs/events/catalog-notes.yaml stays valid.
     */
    public function testTheCommittedNotesFileParses(): void
    {
        $notes = CatalogNotes::fromFile(dirname(__DIR__, 5) . '/docs/events/catalog-notes.yaml');

        self::assertArrayHasKey(\OpenEMR\Events\Services\ServiceSaveEvent::class, $notes->notes);
    }
}
