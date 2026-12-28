<?php

/**
 * Menu labels are stored as plain text and escaped once, where they are shown.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Menu;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Menu\PatientMenuRole;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class MenuLabelEscapingTest extends TestCase
{
    private bool $translationWas = false;

    protected function setUp(): void
    {
        // xl() would otherwise query the translation tables.
        $this->translationWas = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->translationWas);
    }

    #[Test]
    public function labelsStayPlainTextAtEveryLevel(): void
    {
        $child = self::item(['label' => 'Labs & <Imaging>', 'url' => '/labs']);
        $parent = self::item(['label' => 'Tests & Results', 'children' => [$child]]);

        self::update([$parent]);

        self::assertSame('Tests & Results', $parent->label);
        self::assertSame('Labs & <Imaging>', $child->label);
    }

    #[Test]
    public function patientMenuItemEscapesItsLabelOnce(): void
    {
        $item = self::item(['label' => 'Labs & <Imaging>', 'url' => '/labs', 'menu_id' => 'labs']);
        self::update([$item]);

        $html = (new \ReflectionMethod(PatientMenuRole::class, 'navItem'))->invoke(self::role(), $item, '', '');

        self::assertIsString($html);
        self::assertStringContainsString('Labs &amp; &lt;Imaging&gt; </a>', $html);
    }

    /**
     * @param array<string, string|list<\stdClass>> $fields
     */
    private static function item(array $fields): \stdClass
    {
        return (object) $fields;
    }

    /**
     * @param list<\stdClass> $entries
     */
    private static function update(array $entries): void
    {
        (new \ReflectionMethod(PatientMenuRole::class, 'menuUpdateEntries'))->invokeArgs(self::role(), [&$entries]);
    }

    /**
     * A role without its constructor, which needs the kernel's event dispatcher.
     */
    private static function role(): PatientMenuRole
    {
        return (new \ReflectionClass(PatientMenuRole::class))->newInstanceWithoutConstructor();
    }
}
