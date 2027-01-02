<?php

/**
 * Pharmacy Persist Integration Test
 *
 * Exercises the legacy library/classes/Pharmacy.class.php persist() path
 * against the phone_numbers table. Covers the same null-national-digits
 * regression as InsuranceCompanyServiceTest::testLegacyPersistSkipsPhone...,
 * since Pharmacy got the exact same buggy persist() code from PR #10326
 * (the PhoneNumberService consolidation refactor) as InsuranceCompany did.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claude Code
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Rx\Pharmacy;
use OpenEMR\Services\PhoneNumberService;
use OpenEMR\Services\PhoneType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PharmacyPersistTest extends TestCase
{
    /** @var list<int|string> */
    private array $createdIds = [];

    protected function tearDown(): void
    {
        foreach ($this->createdIds as $id) {
            QueryUtils::fetchRecordsNoLog("DELETE FROM `addresses` WHERE `foreign_id` = ?", [$id]);
            QueryUtils::fetchRecordsNoLog("DELETE FROM `phone_numbers` WHERE `foreign_id` = ?", [$id]);
            QueryUtils::fetchRecordsNoLog("DELETE FROM `pharmacies` WHERE `id` = ?", [$id]);
        }
    }

    #[Test]
    public function testLegacyPersistSkipsPhoneWithoutTenDigitNationalNumber(): void
    {
        // Regression for the same TypeError that fired on insurance company
        // edits prior to InsuranceCompany::persist()'s null guard. Pharmacy
        // got identical code from #10326 and crashes identically when a phone
        // PhoneNumber::tryParse accepts doesn't yield a 10-digit NANP national
        // number (e.g. "555-1234").
        $pharmacy = new Pharmacy();
        $pharmacy->set_name('test-fixture-LegacyPersistShortPhone');
        $pharmacy->set_phone('555-1234');

        $pharmacy->persist();
        $pharmacyId = $pharmacy->id;
        $this->assertTrue(is_int($pharmacyId) || is_string($pharmacyId));
        $this->createdIds[] = $pharmacyId;

        $phoneRows = QueryUtils::fetchRecordsNoLog(
            "SELECT id FROM phone_numbers WHERE foreign_id = ?",
            [$pharmacyId]
        );
        $this->assertSame([], $phoneRows);
    }

    #[Test]
    public function testLegacyPersistDoesNotDuplicatePhoneRowsOnResave(): void
    {
        // Same regression as the matching InsuranceCompany test — Pharmacy
        // inherited the duplicate-on-save bug from PR #10326. Without the
        // clear-then-insert in persist() every save added another WORK + FAX
        // pair, and the list view's two LEFT JOINs on phone_numbers
        // multiplied the pharmacy across (work_count * fax_count) result rows.
        $pharmacy = new Pharmacy();
        $pharmacy->set_name('test-fixture-LegacyPersistDuplicate');
        $pharmacy->set_phone('5551234567');
        $pharmacy->set_fax('5559876543');
        $pharmacy->persist();
        $pharmacyId = $pharmacy->id;
        $this->assertTrue(is_int($pharmacyId) || is_string($pharmacyId));
        $this->createdIds[] = $pharmacyId;

        $afterCreate = QueryUtils::fetchRecordsNoLog(
            "SELECT id, type FROM phone_numbers WHERE foreign_id = ?",
            [$pharmacyId]
        );
        $this->assertCount(2, $afterCreate);

        $pharmacy->persist();
        $afterResave = QueryUtils::fetchRecordsNoLog(
            "SELECT id, type FROM phone_numbers WHERE foreign_id = ?",
            [$pharmacyId]
        );
        $this->assertCount(2, $afterResave);

        $pharmacy->set_phone('5551112222');
        $pharmacy->persist();
        $afterEdit = QueryUtils::fetchRecordsNoLog(
            "SELECT area_code, prefix, number, type FROM phone_numbers"
            . " WHERE foreign_id = ?",
            [$pharmacyId]
        );
        $this->assertCount(2, $afterEdit);
        $byType = [];
        foreach ($afterEdit as $row) {
            $rowType = $row['type'];
            $this->assertIsInt($rowType);
            $byType[$rowType] = $row;
        }
        $workRow = $byType[PhoneType::WORK->value] ?? null;
        $this->assertNotNull($workRow);
        $this->assertSame('555', $workRow['area_code']);
        $this->assertSame('111', $workRow['prefix']);
        $this->assertSame('2222', $workRow['number']);
        $faxRow = $byType[PhoneType::FAX->value] ?? null;
        $this->assertNotNull($faxRow);
        $this->assertSame('555', $faxRow['area_code']);
        $this->assertSame('987', $faxRow['prefix']);
        $this->assertSame('6543', $faxRow['number']);
    }

    #[Test]
    public function testLegacyPersistKeepsPhoneRowsOfOtherTypes(): void
    {
        // Same contract as the matching InsuranceCompany test: persist()
        // rewrites only the WORK and FAX rows, so a row of another type keeps
        // its id across a save of the reloaded pharmacy and gains no copy.
        $pharmacy = new Pharmacy();
        $pharmacy->set_name('test-fixture-LegacyPersistOtherType');
        $pharmacy->set_phone('5551234567');
        $pharmacy->set_fax('5559876543');
        $pharmacy->persist();
        $pharmacyId = $pharmacy->id;
        $this->assertTrue(is_int($pharmacyId) || is_string($pharmacyId));
        $this->createdIds[] = $pharmacyId;

        $cellService = new PhoneNumberService();
        $cellService->type = PhoneType::CELL->value;
        $cellId = $cellService->insert(['phone' => '5550001111'], $pharmacyId);

        $reloaded = new Pharmacy($pharmacyId);
        $reloaded->set_phone('5551112222');
        $reloaded->persist();

        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT id, type FROM phone_numbers WHERE foreign_id = ? ORDER BY type',
            [$pharmacyId]
        );
        $this->assertSame(
            [PhoneType::WORK->value, PhoneType::CELL->value, PhoneType::FAX->value],
            array_column($rows, 'type')
        );
        $this->assertSame($cellId, $rows[1]['id']);
    }

    #[Test]
    public function testSetNumberRejectsTypesPersistCannotClear(): void
    {
        $pharmacy = new Pharmacy();
        $this->expectException(\InvalidArgumentException::class);
        $pharmacy->set_number('5550001111', PhoneType::CELL);
    }

    #[Test]
    public function testLegacyPersistCollapsesDuplicateRowsOfReloadedPharmacy(): void
    {
        // Same contract as the matching InsuranceCompany test: saving the
        // reloaded pharmacy keeps one row per type, holding the newest number.
        $pharmacy = new Pharmacy();
        $pharmacy->set_name('test-fixture-LegacyPersistReloadDuplicates');
        $pharmacy->set_phone('5551234567');
        $pharmacy->set_fax('5559876543');
        $pharmacy->persist();
        $pharmacyId = $pharmacy->id;
        $this->assertTrue(is_int($pharmacyId) || is_string($pharmacyId));
        $this->createdIds[] = $pharmacyId;

        $service = new PhoneNumberService();
        $service->type = PhoneType::WORK->value;
        $service->insert(['phone' => '5552223333'], $pharmacyId);
        $service->type = PhoneType::FAX->value;
        $service->insert(['phone' => '5554445555'], $pharmacyId);

        (new Pharmacy($pharmacyId))->persist();

        $this->assertSame(
            [
                ['type' => PhoneType::WORK->value, 'area_code' => '555', 'prefix' => '222', 'number' => '3333'],
                ['type' => PhoneType::FAX->value, 'area_code' => '555', 'prefix' => '444', 'number' => '5555'],
            ],
            QueryUtils::fetchRecordsNoLog(
                'SELECT type, area_code, prefix, number FROM phone_numbers WHERE foreign_id = ? ORDER BY type',
                [$pharmacyId]
            )
        );
    }

    #[Test]
    public function testLegacyPersistKeepsSavedPhoneWhenReplacementCannotBeStored(): void
    {
        // Same contract as the matching InsuranceCompany test: a number
        // persist() cannot store leaves the saved one in place.
        $pharmacy = new Pharmacy();
        $pharmacy->set_name('test-fixture-LegacyPersistUnstorableReplacement');
        $pharmacy->set_phone('5551234567');
        $pharmacy->persist();
        $pharmacyId = $pharmacy->id;
        $this->assertTrue(is_int($pharmacyId) || is_string($pharmacyId));
        $this->createdIds[] = $pharmacyId;

        $reloaded = new Pharmacy($pharmacyId);
        $reloaded->set_phone('555-1234');
        $reloaded->persist();

        $this->assertSame(
            [['area_code' => '555', 'prefix' => '123', 'number' => '4567']],
            QueryUtils::fetchRecordsNoLog(
                'SELECT area_code, prefix, number FROM phone_numbers WHERE foreign_id = ? AND type = ?',
                [$pharmacyId, PhoneType::WORK->value]
            )
        );
    }

    #[Test]
    public function testLegacyPersistKeepsSavedPhoneItCannotLoad(): void
    {
        // Same contract as the matching InsuranceCompany test: a saved row
        // the loader cannot read survives the save.
        $pharmacy = new Pharmacy();
        $pharmacy->set_name('test-fixture-LegacyPersistUnloadableRow');
        $pharmacy->set_fax('5559876543');
        $pharmacy->persist();
        $pharmacyId = $pharmacy->id;
        $this->assertTrue(is_int($pharmacyId) || is_string($pharmacyId));
        $this->createdIds[] = $pharmacyId;

        QueryUtils::sqlInsert(
            'INSERT INTO phone_numbers (id, country_code, area_code, prefix, number, type, foreign_id)'
            . ' SELECT COALESCE(MAX(id), 0) + 1, ?, ?, ?, ?, ?, ? FROM phone_numbers',
            [PhoneNumberService::COUNTRY_CODE, '', '555', '1234', PhoneType::WORK->value, $pharmacyId]
        );

        (new Pharmacy($pharmacyId))->persist();

        $this->assertSame(
            [
                ['type' => PhoneType::WORK->value, 'area_code' => '', 'prefix' => '555', 'number' => '1234'],
                ['type' => PhoneType::FAX->value, 'area_code' => '555', 'prefix' => '987', 'number' => '6543'],
            ],
            QueryUtils::fetchRecordsNoLog(
                'SELECT type, area_code, prefix, number FROM phone_numbers WHERE foreign_id = ? ORDER BY type',
                [$pharmacyId]
            )
        );
    }

    #[Test]
    public function testLegacyPersistKeepsNewestPhoneItCannotLoadOverOlderOne(): void
    {
        // Same contract as the matching InsuranceCompany test: an unloadable
        // newest row is not overwritten by an older loadable one.
        $pharmacy = new Pharmacy();
        $pharmacy->set_name('test-fixture-LegacyPersistUnloadableNewestRow');
        $pharmacy->set_phone('5551234567');
        $pharmacy->persist();
        $pharmacyId = $pharmacy->id;
        $this->assertTrue(is_int($pharmacyId) || is_string($pharmacyId));
        $this->createdIds[] = $pharmacyId;

        QueryUtils::sqlInsert(
            'INSERT INTO phone_numbers (id, country_code, area_code, prefix, number, type, foreign_id)'
            . ' SELECT COALESCE(MAX(id), 0) + 1, ?, ?, ?, ?, ?, ? FROM phone_numbers',
            [PhoneNumberService::COUNTRY_CODE, '', '555', '1234', PhoneType::WORK->value, $pharmacyId]
        );

        $reloaded = new Pharmacy($pharmacyId);
        $this->assertSame('', $reloaded->get_phone());
        $reloaded->persist();

        $this->assertSame(
            [
                ['area_code' => '555', 'prefix' => '123', 'number' => '4567'],
                ['area_code' => '', 'prefix' => '555', 'number' => '1234'],
            ],
            QueryUtils::fetchRecordsNoLog(
                'SELECT area_code, prefix, number FROM phone_numbers WHERE foreign_id = ? AND type = ? ORDER BY id',
                [$pharmacyId, PhoneType::WORK->value]
            )
        );
    }
}
