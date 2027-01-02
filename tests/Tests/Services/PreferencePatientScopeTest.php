<?php

/**
 * Updating or deleting a care experience or treatment preference only touches the given patient's record.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\CareExperiencePreferenceService;
use OpenEMR\Services\TreatmentInterventionPreferenceService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreferencePatientScopeTest extends TestCase
{
    private const OWNER_ID = 987654311;
    private const OTHER_ID = 987654312;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeTestRows();
    }

    protected function tearDown(): void
    {
        $this->removeTestRows();
        parent::tearDown();
    }

    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     * @return array<string, array{string}>
     */
    public static function serviceProvider(): array
    {
        return [
            'care experience' => [CareExperiencePreferenceService::class],
            'treatment intervention' => [TreatmentInterventionPreferenceService::class],
        ];
    }

    #[DataProvider('serviceProvider')]
    public function testUpdateLeavesAnotherPatientsPreferenceUnchanged(string $serviceClass): void
    {
        $service = self::service($serviceClass);
        $id = $this->insertPreference($service, self::OTHER_ID, 'Other note');
        $before = $this->row($service, $id);

        $updated = $service->update($id, ['note' => 'Changed note', 'effective_datetime' => '2026-01-02 03:04:05'], self::OWNER_ID);

        $this->assertFalse($updated);
        $this->assertSame($before, $this->row($service, $id));
    }

    #[DataProvider('serviceProvider')]
    public function testDeleteLeavesAnotherPatientsPreferenceUnchanged(string $serviceClass): void
    {
        $service = self::service($serviceClass);
        $id = $this->insertPreference($service, self::OTHER_ID, 'Other note');

        $deleted = $service->delete($id, self::OWNER_ID);

        $this->assertFalse($deleted);
        $this->assertSame('final', $this->row($service, $id)['status']);
    }

    #[DataProvider('serviceProvider')]
    public function testThePatientsOwnPreferenceIsUpdatedAndDeleted(string $serviceClass): void
    {
        $service = self::service($serviceClass);
        $id = $this->insertPreference($service, self::OWNER_ID, 'Own note');

        $updated = $service->update($id, ['note' => 'Changed note', 'effective_datetime' => '2026-01-02 03:04:05'], self::OWNER_ID);
        $this->assertTrue($updated);
        $this->assertSame('Changed note', $this->row($service, $id)['note']);

        $deleted = $service->delete($id, self::OWNER_ID);
        $this->assertTrue($deleted);
        $this->assertSame('entered-in-error', $this->row($service, $id)['status']);
    }

    private static function service(string $serviceClass): CareExperiencePreferenceService|TreatmentInterventionPreferenceService
    {
        return $serviceClass === CareExperiencePreferenceService::class
            ? new CareExperiencePreferenceService()
            : new TreatmentInterventionPreferenceService();
    }

    private static function table(CareExperiencePreferenceService|TreatmentInterventionPreferenceService $service): string
    {
        return $service instanceof CareExperiencePreferenceService
            ? CareExperiencePreferenceService::TABLE_NAME
            : TreatmentInterventionPreferenceService::TABLE_NAME;
    }

    private function insertPreference(
        CareExperiencePreferenceService|TreatmentInterventionPreferenceService $service,
        int $patientId,
        string $note,
    ): int {
        $id = $service->insert([
            'patient_id' => $patientId,
            'observation_code' => '95541-9',
            'value_type' => 'text',
            'value_text' => 'Test preference',
            'effective_datetime' => '2026-01-01 00:00:00',
            'note' => $note,
        ]);
        $this->assertIsInt($id);
        return $id;
    }

    /**
     * @return array<mixed>
     */
    private function row(CareExperiencePreferenceService|TreatmentInterventionPreferenceService $service, int $id): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT patient_id, note, status, effective_datetime FROM ' . self::table($service) . ' WHERE id = ?',
            [$id]
        );
        $this->assertIsArray($row);
        return $row;
    }

    private function removeTestRows(): void
    {
        foreach ([CareExperiencePreferenceService::TABLE_NAME, TreatmentInterventionPreferenceService::TABLE_NAME] as $table) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM ' . $table . ' WHERE patient_id IN (?, ?)',
                [self::OWNER_ID, self::OTHER_ID]
            );
        }
    }
}
