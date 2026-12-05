<?php

/**
 * Isolated tests for PatientSummaryMenuItems, which adds the Demographics and Notes items to
 * a patient menu that lacks them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Menu;

use OpenEMR\Menu\PatientSummaryMenuItems;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class PatientSummaryMenuItemsTest extends TestCase
{
    #[Test]
    public function missingItemsGoRightAfterTheDashboard(): void
    {
        $menu = PatientSummaryMenuItems::ensure($this->menu('[{"menu_id":"dashboard"},{"menu_id":"history"}]'));

        self::assertSame(['dashboard', 'demographics', 'notes', 'history'], $this->ids($menu));
        $demographics = $menu[1];
        self::assertInstanceOf(\stdClass::class, $demographics);
        self::assertSame('interface/patient_file/summary/demographics.php?page=demographics', $demographics->url);
        self::assertSame(['patients', 'demo'], $demographics->acl_req);
    }

    #[Test]
    public function withoutADashboardTheyGoFirst(): void
    {
        $menu = PatientSummaryMenuItems::ensure($this->menu('[{"menu_id":"history"}]'));

        self::assertSame(['demographics', 'notes', 'history'], $this->ids($menu));
    }

    #[Test]
    public function aMenuThatHasThemIsUnchanged(): void
    {
        $original = $this->menu('[{"menu_id":"dashboard"},{"menu_id":"notes"},{"menu_id":"more","children":[{"menu_id":"demographics"}]}]');

        self::assertSame($original, PatientSummaryMenuItems::ensure($original));
    }

    #[Test]
    public function onlyTheMissingItemIsAdded(): void
    {
        $menu = PatientSummaryMenuItems::ensure($this->menu('[{"menu_id":"dashboard"},{"menu_id":"demographics"}]'));

        self::assertSame(['dashboard', 'notes', 'demographics'], $this->ids($menu));
    }

    /**
     * @return array<mixed>
     */
    private function menu(string $json): array
    {
        $menu = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($menu);

        return $menu;
    }

    /**
     * @param array<mixed> $menu
     * @return list<mixed>
     */
    private function ids(array $menu): array
    {
        return array_map(static fn(mixed $item): mixed => $item instanceof \stdClass ? ($item->menu_id ?? null) : null, array_values($menu));
    }
}
