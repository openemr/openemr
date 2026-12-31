<?php

/**
 * Tests for the encounter form's facility lists: a visit keeps its own facility and
 * billing facility after they stop being a service or billing location.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms\NewPatient;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Forms\NewPatient\EncounterVisitFormController;
use OpenEMR\Services\FacilityService;
use PHPUnit\Framework\TestCase;

final class EncounterVisitFormFacilitiesTest extends TestCase
{
    private const MAIN = 3;
    private const BRANCH = 4;
    private const RETIRED = 7;

    private bool $savedDisableTranslation = false;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 5);
        require_once $root . '/library/translation.inc.php';
        require_once $root . '/interface/forms/newpatient/C_EncounterVisitForm.class.php';
    }

    protected function setUp(): void
    {
        $this->savedDisableTranslation = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->savedDisableTranslation);
    }

    public function testAVisitKeepsAFacilityThatIsNoLongerAServiceLocation(): void
    {
        $facilities = $this->form()->getFacilitiesForTemplate($this->facilityService(), self::RETIRED, self::RETIRED);

        $this->assertSame([self::MAIN, self::BRANCH, self::RETIRED], $this->ids($facilities));
        $this->assertSame([self::RETIRED], $this->selectedIds($facilities));
        $this->assertSame('Old Office (Not a Service Location)', $facilities[2]['name']);
        $this->assertSame('22', $facilities[2]['pos_code']);
    }

    public function testAVisitAtAServiceLocationGetsTheListAsItIs(): void
    {
        $facilities = $this->form()->getFacilitiesForTemplate($this->facilityService(), self::BRANCH, self::BRANCH);

        $this->assertSame([self::MAIN, self::BRANCH], $this->ids($facilities));
        $this->assertSame([self::BRANCH], $this->selectedIds($facilities));
    }

    public function testANewVisitIsNotOfferedAFacilityThatIsNoLongerAServiceLocation(): void
    {
        // A user whose default facility is no longer a service location starts a new visit.
        $facilities = $this->form()->getFacilitiesForTemplate($this->facilityService(), self::RETIRED);

        $this->assertSame([self::MAIN, self::BRANCH], $this->ids($facilities));
        $this->assertSame([], $this->selectedIds($facilities));
    }

    public function testAVisitKeepsABillingFacilityThatIsNoLongerABillingLocation(): void
    {
        $billing = $this->form()->getBillingFacilityForTemplate($this->facilityService(), (string) self::RETIRED, self::RETIRED);

        $this->assertSame([self::MAIN, self::RETIRED], $this->ids($billing));
        $this->assertSame([self::RETIRED], $this->selectedIds($billing));
        $this->assertSame('Old Office (Not a Billing Location)', $billing[1]['name']);
    }

    public function testAVisitAtABillingLocationGetsTheListAsItIs(): void
    {
        $billing = $this->form()->getBillingFacilityForTemplate($this->facilityService(), (string) self::MAIN, self::MAIN);

        $this->assertSame([self::MAIN], $this->ids($billing));
        $this->assertSame([self::MAIN], $this->selectedIds($billing));
    }

    public function testANewVisitIsNotOfferedAnAppointmentBillingFacilityThatIsNoLongerABillingLocation(): void
    {
        // A new visit's billing facility comes from today's appointment, which points at the retired facility.
        $billing = $this->form()->getBillingFacilityForTemplate($this->facilityService(), (string) self::RETIRED);

        $this->assertSame([self::MAIN], $this->ids($billing));
        $this->assertSame([], $this->selectedIds($billing));
    }

    private function form(): EncounterVisitFormController
    {
        return (new \ReflectionClass(EncounterVisitFormController::class))->newInstanceWithoutConstructor();
    }

    private function facilityService(): FacilityService
    {
        $service = $this->createStub(FacilityService::class);
        $service->method('getAllServiceLocations')->willReturn([
            ['id' => (string) self::MAIN, 'name' => 'Main Clinic', 'pos_code' => '11'],
            ['id' => (string) self::BRANCH, 'name' => 'Branch Clinic', 'pos_code' => '11'],
        ]);
        $service->method('getAllBillingLocations')->willReturn([
            ['id' => (string) self::MAIN, 'name' => 'Main Clinic'],
        ]);
        $service->method('getById')->willReturnCallback(
            static fn(mixed $id): ?array => is_numeric($id) && (int) $id === self::RETIRED
                ? ['id' => (string) self::RETIRED, 'name' => 'Old Office', 'pos_code' => '22']
                : null
        );
        return $service;
    }

    /**
     * @param array<array{id: mixed, selected: bool}> $list
     * @return list<int>
     */
    private function ids(array $list): array
    {
        $ids = [];
        foreach ($list as $item) {
            $ids[] = is_numeric($item['id']) ? (int) $item['id'] : 0;
        }
        return $ids;
    }

    /**
     * @param array<array{id: mixed, selected: bool}> $list
     * @return list<int>
     */
    private function selectedIds(array $list): array
    {
        return $this->ids(array_filter($list, static fn(array $f): bool => $f['selected']));
    }
}
