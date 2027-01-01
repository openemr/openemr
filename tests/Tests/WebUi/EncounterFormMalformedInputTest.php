<?php

/**
 * The encounter form save pages refuse a malformed form id or sensitivity (`id[]=1`). They read a
 * missing id as "add a new form" and an empty sensitivity as "none", so a malformed value must not
 * be read as either.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md). The patients it adds cannot be deleted
 * over HTTP, so they are left behind.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use PHPUnit\Framework\TestCase;

final class EncounterFormMalformedInputTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    public function testMalformedFormIdAddsNoForm(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');

        $pages = [
            'aftercare_plan/save.php' => [],
            'clinical_instructions/save.php' => [],
            'misc_billing_options/save.php' => [],
            'transfer_summary/save.php' => [],
            'treatment_plan/save.php' => [],
            'LBF/new.php' => ['formname' => 'LBFfixture'],
            'group_attendance/save.php' => ['mode' => 'update'],
        ];
        foreach ($pages as $page => $query) {
            $response = $admin->post($this->baseUrl . '/interface/forms/' . $page, [
                'query' => $query + ['id' => ['1']],
                'form_params' => ['csrf_token_form' => $token, 'instruction' => 'Fixture', 'bn_save' => 'Save'],
            ]);
            self::assertSame(404, $response->getStatusCode(), $page . ': ' . $response->getBody());
        }

        $summary = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        foreach (array_keys($pages) as $page) {
            self::assertStringNotContainsString('id="' . dirname($page) . '~', $summary, $page . ' added no form');
        }
    }

    public function testMalformedSensitivityIsNotSavedAsNone(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'high');
        $note = $this->addNote($admin, $token);

        $refused = $admin->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'update',
            'id' => $this->encounterFormId($admin, $token, $pid, $encounter),
            'form_date' => '2026-12-01',
            'form_sensitivity' => ['high'],
            'facility_id' => '3',
            'billing_facility' => '3',
            'pc_catid' => '5',
            'reason' => 'Fixture',
        ]]);
        self::assertSame(403, $refused->getStatusCode(), 'patient encounter: ' . $refused->getBody());

        [$clinician, $clinicianToken] = $this->signIn($this->addClinician($admin, $token), self::CLINICIAN_PASSWORD);
        $this->assertRefused($this->openEncounter($clinician, $clinicianToken, $pid, $encounter), 403, $note, 'the encounter keeps its sensitivity');

        $this->addGroup($admin, $token);
        $refused = $admin->post($this->baseUrl . '/interface/forms/newGroupEncounter/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new',
            'form_date' => '2026-12-01',
            'form_sensitivity' => ['high'],
            'facility_id' => '3',
            'pc_catid' => '5',
        ]]);
        self::assertSame(403, $refused->getStatusCode(), 'group encounter: ' . $refused->getBody());
    }
}
