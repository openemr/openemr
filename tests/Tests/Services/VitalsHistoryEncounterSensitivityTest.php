<?php

/**
 * Database tests that a patient's vitals history follows the sensitivity of the encounters the
 * vitals were recorded in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\EncounterSensitivityFilter;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\VitalsService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class VitalsHistoryEncounterSensitivityTest extends TestCase
{
    private const CLINICIAN = 'phpunit-vitals-clinician';

    private const ADMIN = 'admin';

    private const PUBPID = 'phpunit-vitals-history-sensitivity';

    /** 'retired' stands for a sensitivity that is no longer in the ACL. */
    private const ALL_NOTES = ['high', 'no encounter', 'none', 'normal', 'null', 'retired'];

    private mixed $previousUser;

    private int $pid;

    protected function setUp(): void
    {
        $this->previousUser = SessionWrapperFactory::getInstance()->getActiveSession()->get('authUser');
        $this->removeTestRows();
        AclExtended::setUserAro(['Clinicians'], self::CLINICIAN, 'Vitals', '', 'Clinician');

        $patient = (new PatientService())->insert([
            'DOB' => '1975-04-05',
            'fname' => 'Vitals',
            'lname' => 'History',
            'sex' => 'Female',
            'pubpid' => self::PUBPID,
        ])->getFirstDataResult();
        $this->assertIsArray($patient);
        $this->assertIsNumeric($patient['pid']);
        $this->pid = (int) $patient['pid'];

        $this->vitals('no encounter', 0);
        $this->vitals('null', $this->encounter(null));
        $this->vitals('none', $this->encounter(''));
        $this->vitals('normal', $this->encounter('normal'));
        $this->vitals('high', $this->encounter('high'));
        $this->vitals('retired', $this->encounter('retired'));
    }

    protected function tearDown(): void
    {
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', $this->previousUser);
        $this->removeTestRows();
    }

    #[Test]
    public function aUserSeesTheVitalsOfTheEncountersTheyMayOpen(): void
    {
        $this->signIn(self::CLINICIAN);

        $this->assertSame(['no encounter', 'none', 'normal', 'null'], $this->historyNotes(new VitalsService()));
    }

    #[Test]
    public function aSuperuserSeesEveryVital(): void
    {
        $this->signIn(self::ADMIN);

        $this->assertSame(self::ALL_NOTES, $this->historyNotes(new VitalsService()));
    }

    #[Test]
    public function aGivenFilterReplacesTheSignedInUsers(): void
    {
        $this->signIn(self::ADMIN);

        $service = new VitalsService(sensitivityFilter: EncounterSensitivityFilter::allowing('high'));

        $this->assertSame(['high', 'no encounter', 'none', 'null'], $this->historyNotes($service));
    }

    #[Test]
    public function theHistoryLeavesOutTheGivenForm(): void
    {
        $this->signIn(self::CLINICIAN);
        $formId = QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `form_vitals` WHERE `pid` = ? AND `note` = ?',
            'id',
            [$this->pid, 'normal']
        );
        $this->assertIsNumeric($formId);

        $this->assertSame(['no encounter', 'none', 'null'], $this->historyNotes(new VitalsService(), (int) $formId));
    }

    private function signIn(string $username): void
    {
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', $username);
    }

    /**
     * @return list<string> the notes of the vitals in the patient's history, sorted
     */
    private function historyNotes(VitalsService $service, ?int $excludeFormId = null): array
    {
        $notes = [];
        foreach ($service->getVitalsHistoryForPatient($this->pid, $excludeFormId) as $record) {
            $this->assertIsArray($record);
            $this->assertIsString($record['note']);
            $notes[] = $record['note'];
        }
        sort($notes);
        return $notes;
    }

    private function encounter(?string $sensitivity): int
    {
        $encounter = QueryUtils::generateId();
        QueryUtils::sqlInsert(
            'INSERT INTO `form_encounter` (`date`, `pid`, `encounter`, `sensitivity`) VALUES (NOW(), ?, ?, ?)',
            [$this->pid, $encounter, $sensitivity]
        );
        return $encounter;
    }

    private function vitals(string $note, int $encounter): void
    {
        $formId = QueryUtils::sqlInsert(
            'INSERT INTO `form_vitals` (`date`, `pid`, `note`, `pulse`) VALUES (NOW(), ?, ?, 70)',
            [$this->pid, $note]
        );
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `forms` (
                `date`, `encounter`, `form_name`, `form_id`, `pid`, `formdir`, `deleted`
            )
            VALUES (NOW(), ?, 'Vitals', ?, ?, 'vitals', 0)
            SQL,
            [$encounter, $formId, $this->pid]
        );
    }

    private function removeTestRows(): void
    {
        foreach (QueryUtils::fetchTableColumn('SELECT `pid` FROM `patient_data` WHERE `pubpid` = ?', 'pid', [self::PUBPID]) as $pid) {
            foreach (['form_vitals', 'patient_data'] as $table) {
                $uuids = "SELECT `uuid` FROM `$table` WHERE `pid` = ?";
                $mapped = "SELECT `uuid` FROM `uuid_mapping` WHERE `target_uuid` IN ($uuids)";
                QueryUtils::sqlStatementThrowException("DELETE FROM `uuid_registry` WHERE `uuid` IN ($mapped)", [$pid]);
                QueryUtils::sqlStatementThrowException("DELETE FROM `uuid_mapping` WHERE `target_uuid` IN ($uuids)", [$pid]);
                QueryUtils::sqlStatementThrowException("DELETE FROM `uuid_registry` WHERE `uuid` IN ($uuids)", [$pid]);
            }
            foreach (['forms', 'form_vitals', 'form_encounter', 'patient_data'] as $table) {
                QueryUtils::sqlStatementThrowException("DELETE FROM `$table` WHERE `pid` = ?", [$pid]);
            }
        }
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `gacl_groups_aro_map` WHERE `aro_id` IN (SELECT `id` FROM `gacl_aro` WHERE `value` = ?)',
            [self::CLINICIAN]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM `gacl_aro` WHERE `value` = ?', [self::CLINICIAN]);
    }
}
