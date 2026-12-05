<?php

/**
 * Isolated tests for PageLayoutParser, which reads a page layout file.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Layout;

use OpenEMR\Patient\Layout\InvalidPageLayoutException;
use OpenEMR\Patient\Layout\LayoutEntry;
use OpenEMR\Patient\Layout\LayoutEntryKind;
use OpenEMR\Patient\Layout\LayoutPage;
use OpenEMR\Patient\Layout\LayoutRegion;
use OpenEMR\Patient\Layout\PageLayoutParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class PageLayoutParserTest extends TestCase
{
    #[Test]
    public function theClassicLayoutPlacesTheRegistryCardsWhereTheDashboardHasThem(): void
    {
        $json = file_get_contents(dirname(__DIR__, 5) . '/interface/patient_file/summary/layouts/classic.json');
        self::assertIsString($json);

        $layout = (new PageLayoutParser())->parse('classic', $json);

        self::assertSame('classic', $layout->id);
        self::assertSame('Classic', $layout->label);
        self::assertSame([], $layout->otherPages);
        self::assertSame([], self::keys($layout->dashboard, LayoutRegion::Top));
        self::assertSame(
            ['section:primary', 'demographics', 'billing', 'insurance', 'messages', 'patient_reminders', 'disclosures', 'amendments', '@fixed'],
            self::keys($layout->dashboard, LayoutRegion::Main)
        );
        self::assertSame(
            ['section:secondary', 'patient_portal', 'erx', 'photos', '@fixed', 'delete_patient'],
            self::keys($layout->dashboard, LayoutRegion::Side)
        );
        self::assertSame([], self::keys($layout->dashboard, LayoutRegion::Bottom));
    }

    #[Test]
    public function otherPagesHaveALabelAndAPlaceInThePatientMenu(): void
    {
        $layout = (new PageLayoutParser())->parse('split', (string) json_encode([
            'label' => 'Split',
            'pages' => [
                ['id' => 'notes', 'label' => 'Notes', 'main' => ['messages'], 'side' => ['section:notes']],
                self::dashboard(),
                ['id' => 'admin', 'label' => 'Admin', 'menu_after' => 'notes', 'bottom' => ['delete_patient']],
            ],
        ]));

        self::assertSame('Split', $layout->label);
        self::assertSame(['notes', 'admin'], array_map(static fn(LayoutPage $page): string => $page->id, $layout->otherPages));
        $notes = $layout->page('notes');
        self::assertNotNull($notes);
        self::assertSame('Notes', $notes->label);
        self::assertSame(LayoutPage::DASHBOARD, $notes->menuAfter);
        self::assertSame(['messages'], self::keys($notes, LayoutRegion::Main));
        $section = $notes->entries(LayoutRegion::Side)[0];
        self::assertSame(LayoutEntryKind::Section, $section->kind);
        self::assertSame('notes', $section->name);
        self::assertSame('notes', $layout->page('admin')?->menuAfter);
        self::assertSame($layout->dashboard, $layout->page(LayoutPage::DASHBOARD));
        self::assertNull($layout->dashboard->menuAfter);
        self::assertNull($layout->page('missing'));
    }

    #[Test]
    public function theDashboardLabelAndTheLayoutLabelHaveDefaults(): void
    {
        $layout = (new PageLayoutParser())->parse('mine', (string) json_encode(['pages' => [self::dashboard()]]));

        self::assertSame('mine', $layout->label);
        self::assertSame('Dashboard', $layout->dashboard->label);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidProvider(): array
    {
        $dashboard = self::dashboard();
        $encode = static fn(mixed $data): string => (string) json_encode($data);

        return [
            'not JSON' => ['{', 'not valid JSON'],
            'a list' => ['[]', 'must be a JSON object'],
            'no pages' => [$encode(['label' => 'x']), '"pages"'],
            'no dashboard' => [$encode(['pages' => [['id' => 'notes', 'label' => 'Notes']]]), 'no dashboard page'],
            'two dashboards' => [$encode(['pages' => [$dashboard, ['id' => 'dashboard', 'main' => [], 'side' => []]]]), "page 'dashboard' twice"],
            'same page twice' => [$encode(['pages' => [$dashboard, ['id' => 'a', 'label' => 'A'], ['id' => 'a', 'label' => 'B']]]), "page 'a' twice"],
            'bad page id' => [$encode(['pages' => [$dashboard, ['id' => 'Bad Id', 'label' => 'B']]]), 'needs an id'],
            'page without label' => [$encode(['pages' => [$dashboard, ['id' => 'notes']]]), 'needs a label'],
            'empty label' => [$encode(['label' => ' ', 'pages' => [$dashboard]]), '"label" must be a non-empty string'],
            'region not a list' => [$encode(['pages' => [['id' => 'dashboard', 'main' => 'demographics', 'side' => ['@fixed']]]]), '"main" must be a list'],
            'bad entry' => [$encode(['pages' => [['id' => 'dashboard', 'main' => ['@fixed', 'Not A Card'], 'side' => ['@fixed']]]]), 'not a card id'],
            'empty section' => [$encode(['pages' => [['id' => 'dashboard', 'main' => ['@fixed', 'section:'], 'side' => ['@fixed']]]]), 'not a card id'],
            'card twice' => [$encode(['pages' => [$dashboard, ['id' => 'notes', 'label' => 'Notes', 'main' => ['demographics']]]]), '"demographics" is placed more than once'],
            'section twice' => [$encode(['pages' => [['id' => 'dashboard', 'main' => ['@fixed', 'section:primary'], 'side' => ['@fixed', 'section:primary']]]]), 'more than once'],
            'fixed twice in a column' => [$encode(['pages' => [['id' => 'dashboard', 'main' => ['@fixed', '@fixed'], 'side' => ['@fixed']]]]), 'more than once'],
            'fixed missing from main' => [$encode(['pages' => [['id' => 'dashboard', 'main' => [], 'side' => ['@fixed']]]]), 'needs "@fixed" in "main"'],
            'fixed in the top row' => [$encode(['pages' => [['id' => 'dashboard', 'top' => ['@fixed'], 'main' => ['@fixed'], 'side' => ['@fixed']]]]), 'belongs only'],
            'fixed on another page' => [$encode(['pages' => [$dashboard, ['id' => 'notes', 'label' => 'Notes', 'main' => ['@fixed']]]]), 'belongs only'],
        ];
    }

    #[Test]
    #[DataProvider('invalidProvider')]
    public function aFileThatCantBeUsedSaysWhy(string $json, string $problem): void
    {
        $this->expectException(InvalidPageLayoutException::class);
        $this->expectExceptionMessage($problem);

        (new PageLayoutParser())->parse('mine', $json);
    }

    #[Test]
    public function theLayoutIdMustBeUsable(): void
    {
        $this->expectException(InvalidPageLayoutException::class);

        (new PageLayoutParser())->parse('../classic', (string) json_encode(['pages' => [self::dashboard()]]));
    }

    #[Test]
    public function entriesParseFromTheirLayoutFileText(): void
    {
        self::assertSame(LayoutEntryKind::Fixed, LayoutEntry::parse(' @fixed ')?->kind);
        self::assertSame('section:my module', LayoutEntry::parse('section: my module ')?->key());
        self::assertSame(LayoutEntryKind::Card, LayoutEntry::parse('patient_reminders')?->kind);
        self::assertNull(LayoutEntry::parse('@other'));
        self::assertNull(LayoutEntry::parse(''));
    }

    /**
     * @return array{id: string, main: list<string>, side: list<string>}
     */
    private static function dashboard(): array
    {
        return ['id' => 'dashboard', 'main' => ['demographics', '@fixed'], 'side' => ['@fixed']];
    }

    /**
     * @return list<string>
     */
    private static function keys(LayoutPage $page, LayoutRegion $region): array
    {
        return array_map(static fn(LayoutEntry $entry): string => $entry->key(), $page->entries($region));
    }
}
