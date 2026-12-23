<?php

/**
 * Click handler of the Eye Exam Quick Pick links.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Common\Utils\Json;
use OpenEMR\Forms\EyeMag\QuickPickLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuickPickLinkTest extends TestCase
{
    public function testPlainEntryFillsOneSide(): void
    {
        $onclick = QuickPickLink::onclick('ANTSEG', 'OD', 'CONJ', 'quiet', 'ADD');

        self::assertSame('fill_QP_field("ANTSEG","OD","CONJ","quiet","ADD");', self::script($onclick));
    }

    public function testBothEyesUseTheTwoFieldFiller(): void
    {
        $onclick = QuickPickLink::onclick('ANTSEG', 'OU', 'CONJ', 'quiet', 'REPLACE');

        self::assertSame('fill_QP_2fields("ANTSEG","OU","CONJ","quiet","REPLACE");', self::script($onclick));
    }

    public function testBothSidesUseTheTwoFieldFiller(): void
    {
        $onclick = QuickPickLink::onclick('EXT', 'B', 'LL', 'normal', 'APPEND');

        self::assertSame('fill_QP_2fields("EXT","B","LL","normal","APPEND");', self::script($onclick));
    }

    #[DataProvider('noteProvider')]
    public function testNoteArrivesAsOneArgument(string $note): void
    {
        $onclick = QuickPickLink::onclick('RETINA', 'OS', 'DISC', $note, 'ADD');

        self::assertSame(['RETINA', 'OS', 'DISC', $note, 'ADD'], self::arguments($onclick, 'fill_QP_field'));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noteProvider(): array
    {
        return [
            'apostrophe' => ["pt's lids"],
            'quote and parenthesis' => ["lid'), other('x"],
            'double quote' => ['3" lesion'],
            'backslash' => ['a\\'],
            'markup' => ['<b>flat</b>'],
            'ampersand entity' => ['&#039;'],
        ];
    }

    /**
     * Decode the attribute value the way the browser's HTML parser does before the handler runs.
     */
    private static function script(string $onclick): string
    {
        return html_entity_decode($onclick, ENT_QUOTES | ENT_HTML5);
    }

    /**
     * @return list<mixed>
     */
    private static function arguments(string $onclick, string $function): array
    {
        $script = self::script($onclick);
        $prefix = $function . '(';
        self::assertStringStartsWith($prefix, $script);
        self::assertStringEndsWith(');', $script);

        $arguments = Json::decode('[' . substr($script, strlen($prefix), -2) . ']');
        self::assertIsList($arguments);
        return $arguments;
    }
}
