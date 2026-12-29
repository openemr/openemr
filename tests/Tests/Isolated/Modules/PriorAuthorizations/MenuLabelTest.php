<?php

/**
 * The prior authorizations module adds its report to the menu with a plain-text label, because the menu escapes labels when it shows them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\PriorAuthorizations;

use OpenEMR\Common\Translation\TranslationCache;
use OpenEMR\Core\ModulesClassLoader;
use OpenEMR\Menu\MenuEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class MenuLabelTest extends TestCase
{
    private const ENGLISH = 1;

    private static EventDispatcher $dispatcher;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 5);
        // The bootstrap file reads these two variables from the scope that includes it.
        $classLoader = new ModulesClassLoader($root);
        $eventDispatcher = new EventDispatcher();
        require_once $root . '/interface/modules/custom_modules/oe-module-prior-authorizations/openemr.bootstrap.php';
        self::$dispatcher = $eventDispatcher;
    }

    protected function setUp(): void
    {
        TranslationCache::warmWith(self::ENGLISH, ['Authorizations' => 'Approvals & <Referrals>']);
    }

    protected function tearDown(): void
    {
        TranslationCache::reset();
    }

    #[Test]
    public function theReportIsAddedUnderInsuranceWithATranslatedLabelThatIsNotEscaped(): void
    {
        $insurance = self::insuranceMenu();
        $reports = (object) ['menu_id' => 'repimg', 'children' => [$insurance]];

        self::$dispatcher->dispatch(new MenuEvent([$reports]), MenuEvent::MENU_UPDATE);

        self::assertIsArray($insurance->children);
        self::assertSame(['Approvals & <Referrals>'], array_column($insurance->children, 'label'));
    }

    private static function insuranceMenu(): \stdClass
    {
        return (object) ['label' => 'Insurance', 'children' => []];
    }
}
