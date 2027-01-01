<?php

/**
 * A therapy group's forms open and save for the group that is open, with the access the group's
 * encounter page asks for: the form's permission, the group encounter log, and the sensitivity of
 * the group's encounter.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

use function Symfony\Component\String\u;

final class GroupFormPageAccessTest extends TestCase
{
    use PermissionGroupFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const ATTENDANCE = '/interface/forms/group_attendance/';
    private const GROUP_ENCOUNTER = '/interface/forms/newGroupEncounter/';
    private const VIEW_FORM = '/interface/patient_file/encounter/view_form.php';
    private const SUMMARY = '/interface/patient_file/encounter/forms.php';

    private const GROUPS = 'View/Add/Update groups';
    private const GROUP_LOG = 'Group encounter log';
    private const FORM_PERMISSIONS = [
        'Appointments (write,wsome optional)',
        'Notes - my encounters (write,addonly optional)',
        'Normal',
    ];

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    protected function tearDown(): void
    {
        $this->removePermissionGroups();
    }

    /**
     * Saves one participant's attendance: on a new form when the id is '', else on that one.
     */
    private function saveAttendance(Client $http, string $token, string $id, string $participant, string $comment): ResponseInterface
    {
        return $http->post($this->baseUrl . self::ATTENDANCE . 'save.php', [
            'query' => $id === '' ? ['mode' => 'new'] : ['mode' => 'update', 'id' => $id],
            'form_params' => [
                'csrf_token_form' => $token,
                'patientData' => [$participant => ['status' => '', 'comment' => $comment]],
            ],
        ]);
    }

    /**
     * Saves the group encounter form with this id and reason, as the signed-in user.
     */
    private function saveGroupEncounter(Client $http, string $token, string $id, string $reason): ResponseInterface
    {
        return $http->post($this->baseUrl . self::GROUP_ENCOUNTER . 'save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'update',
            'id' => $id,
            'form_date' => '2026-12-01',
            'form_sensitivity' => 'normal',
            'facility_id' => '3',
            'billing_facility' => '3',
            'pc_catid' => '5',
            'reason' => $reason,
        ]]);
    }

    /**
     * Reads the id of the open group encounter's form of this kind from the encounter page.
     */
    private function groupFormId(Client $admin, string $form): string
    {
        $summary = (string)$admin->get($this->baseUrl . self::SUMMARY)->getBody();
        $id = u($summary)->match('/id="' . $form . '~(\d+)"/')[1] ?? null;
        $this->assertIsString($id, 'the group encounter lists the ' . $form . ' form: ' . $summary);
        return $id;
    }

    private function open(Client $http, string $page, string $id): ResponseInterface
    {
        return $http->get($this->baseUrl . $page, ['query' => ['id' => $id]]);
    }

    /**
     * Adds a group with one encounter of this sensitivity, holding an attendance form, all open in
     * admin's session.
     *
     * @return array{group: string, encounter: string, form: string, attendance: string, comment: string}
     */
    private function addGroupWithForms(Client $admin, string $token, string $participant, string $sensitivity = 'normal'): array
    {
        $group = $this->addGroup($admin, $token);
        $encounter = $this->addGroupEncounter($admin, $token, $sensitivity);
        $this->assertSame(200, $this->openEncounter($admin, $token, '0', $encounter)->getStatusCode(), 'the group encounter opens');
        $comment = 'Fixture attendance ' . self::letters();
        $this->assertSame(200, $this->saveAttendance($admin, $token, '', $participant, $comment)->getStatusCode(), 'attendance saved');
        return [
            'group' => $group,
            'encounter' => $encounter,
            'form' => $this->groupFormId($admin, 'newGroupEncounter'),
            'attendance' => $this->groupFormId($admin, 'group_attendance'),
            'comment' => $comment,
        ];
    }

    /**
     * Signs in a user who holds the form permissions and these, with the group and encounter open.
     *
     * @param list<string> $groupPermissions
     *
     * @return array{Client, string}
     */
    private function signInToGroup(Client $admin, string $token, array $groupPermissions, string $group, string $encounter): array
    {
        $username = $this->addUserHolding($admin, $token, 'write', [...self::FORM_PERMISSIONS, ...$groupPermissions]);
        [$http, $userToken] = $this->signIn($username, self::CLINICIAN_PASSWORD);
        $this->openGroup($http, $userToken, $group);
        $this->assertSame(200, $this->openEncounter($http, $userToken, '0', $encounter)->getStatusCode(), 'the group encounter opens');
        return [$http, $userToken];
    }

    #[Test]
    public function aUserReopensAndChangesTheOpenGroupsForms(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $participant = $this->addPatient($admin, $token);
        $saved = $this->addGroupWithForms($admin, $token, $participant);
        [$http, $userToken] = $this->signInToGroup($admin, $token, [self::GROUPS, self::GROUP_LOG], $saved['group'], $saved['encounter']);

        // The encounter page's Edit button opens both forms through view_form.php.
        $attendance = ['query' => ['formname' => 'group_attendance', 'id' => $saved['attendance']]];
        $this->assertShows($http->get($this->baseUrl . self::VIEW_FORM, $attendance), $saved['comment'], 'attendance from the encounter page');
        $encounterForm = ['query' => ['formname' => 'newGroupEncounter', 'id' => $saved['form']]];
        $this->assertShows($http->get($this->baseUrl . self::VIEW_FORM, $encounterForm), 'Fixture normal group encounter', 'group encounter form from the encounter page');
        $this->assertShows($http->get($this->baseUrl . self::ATTENDANCE . 'new.php'), $saved['comment'], 'the menu opens the existing attendance form');

        $comment = 'Fixture change ' . self::letters();
        $this->assertSame(200, $this->saveAttendance($http, $userToken, $saved['attendance'], $participant, $comment)->getStatusCode(), 'attendance changed');
        $this->assertShows($this->open($http, self::ATTENDANCE . 'view.php', $saved['attendance']), $comment, 'the attendance change is saved');
        $reason = 'Fixture reason ' . self::letters();
        $this->assertSame(200, $this->saveGroupEncounter($http, $userToken, $saved['form'], $reason)->getStatusCode(), 'group encounter changed');
        $this->assertShows($this->open($http, self::GROUP_ENCOUNTER . 'view.php', $saved['form']), $reason, 'the group encounter change is saved');
    }

    #[Test]
    public function aUserStartsAnEncounterForAGroupOpenedAfterAnother(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->addGroup($admin, $token);
        $first = $this->addGroupEncounter($admin, $token, 'normal');
        $this->openEncounter($admin, $token, '0', $first);

        // The session still names the first group's encounter.
        $this->addGroup($admin, $token);
        $this->assertSame(200, $admin->get($this->baseUrl . self::GROUP_ENCOUNTER . 'new.php')->getStatusCode(), 'the blank form opens');
        $this->addGroupEncounter($admin, $token, 'normal');
    }

    #[Test]
    public function aFormOfAnotherGroupStaysClosed(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $participant = $this->addPatient($admin, $token);
        $other = $this->addGroupWithForms($admin, $token, $participant);
        $reason = 'Fixture reason ' . self::letters();
        $this->assertSame(200, $this->saveGroupEncounter($admin, $token, $other['form'], $reason)->getStatusCode(), "the other group's reason is set");

        $open = $this->addGroupWithForms($admin, $token, $participant);
        [$http, $userToken] = $this->signInToGroup($admin, $token, [self::GROUPS, self::GROUP_LOG], $open['group'], $open['encounter']);

        foreach (['new.php', 'view.php'] as $page) {
            $this->assertRefused($this->open($http, self::ATTENDANCE . $page, $other['attendance']), 404, $other['comment'], 'group_attendance/' . $page);
        }
        $this->assertRefused($this->open($http, self::GROUP_ENCOUNTER . 'view.php', $other['form']), 404, $reason, 'newGroupEncounter/view.php');
        // A posted id does not stand in for the one the page checked.
        $posted = $http->post($this->baseUrl . self::GROUP_ENCOUNTER . 'view.php', [
            'query' => ['id' => $open['form']], 'form_params' => ['id' => $other['form']],
        ]);
        $this->assertStringNotContainsString($reason, (string)$posted->getBody(), 'newGroupEncounter/view.php with a posted id');
        foreach (['group_attendance' => $other['attendance'], 'newGroupEncounter' => $other['form']] as $form => $id) {
            $linked = $http->get($this->baseUrl . self::VIEW_FORM, ['query' => ['formname' => $form, 'id' => $id]]);
            self::assertSame(404, $linked->getStatusCode(), $form . ' from the encounter page');
        }

        $stray = 'Fixture stray ' . self::letters();
        $this->assertRefused($this->saveAttendance($http, $userToken, $other['attendance'], $participant, $stray), 404, $other['comment'], 'group_attendance/save.php');
        $this->assertRefused($this->saveGroupEncounter($http, $userToken, $other['form'], $stray), 404, $reason, 'newGroupEncounter/save.php');

        $this->openGroup($admin, $token, $other['group']);
        $this->openEncounter($admin, $token, '0', $other['encounter']);
        $this->assertShows($this->open($admin, self::ATTENDANCE . 'view.php', $other['attendance']), $other['comment'], 'the attendance form is unchanged');
        $this->assertShows($this->open($admin, self::GROUP_ENCOUNTER . 'view.php', $other['form']), $reason, 'the group encounter is unchanged');
    }

    /**
     * Attendance rows take the open encounter's date and appointment.
     */
    #[Test]
    public function anAttendanceFormSavesOnlyInItsOwnEncounter(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $participant = $this->addPatient($admin, $token);
        $saved = $this->addGroupWithForms($admin, $token, $participant);
        $second = $this->addGroupEncounter($admin, $token, 'normal');
        $this->openEncounter($admin, $token, '0', $second);

        $this->assertRefused($this->saveAttendance($admin, $token, $saved['attendance'], $participant, 'Fixture stray'), 404, $saved['comment'], 'group_attendance/save.php');
        $this->assertShows($this->open($admin, self::ATTENDANCE . 'view.php', $saved['attendance']), $saved['comment'], 'the attendance form is unchanged');
    }

    #[Test]
    public function aUserWithoutTheSensitivityOpensAndSavesNoGroupForm(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $participant = $this->addPatient($admin, $token);
        $high = $this->addGroupWithForms($admin, $token, $participant, 'high');
        $normal = $this->addGroupEncounter($admin, $token, 'normal');
        [$http, $userToken] = $this->signInToGroup($admin, $token, [self::GROUPS, self::GROUP_LOG], $high['group'], $normal);

        $reason = 'Fixture high group encounter';
        $this->assertRefused($this->open($http, self::ATTENDANCE . 'view.php', $high['attendance']), 403, $high['comment'], 'group_attendance/view.php');
        $this->assertRefused($this->open($http, self::GROUP_ENCOUNTER . 'view.php', $high['form']), 403, $reason, 'newGroupEncounter/view.php');
        $this->assertRefused($this->saveAttendance($http, $userToken, $high['attendance'], $participant, 'Fixture stray'), 403, $high['comment'], 'group_attendance/save.php');
        $this->assertRefused($this->saveGroupEncounter($http, $userToken, $high['form'], 'Fixture stray'), 403, $reason, 'newGroupEncounter/save.php');
    }

    #[Test]
    public function aUserWithoutTheGroupEncounterLogOpensAndSavesNoGroupForm(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $participant = $this->addPatient($admin, $token);
        $saved = $this->addGroupWithForms($admin, $token, $participant);
        [$http, $userToken] = $this->signInToGroup($admin, $token, [self::GROUPS], $saved['group'], $saved['encounter']);

        $this->assertRefused($this->open($http, self::ATTENDANCE . 'view.php', $saved['attendance']), 403, $saved['comment'], 'group_attendance/view.php');
        $this->assertRefused($this->open($http, self::GROUP_ENCOUNTER . 'view.php', $saved['form']), 403, 'Fixture normal group encounter', 'newGroupEncounter/view.php');
        $this->assertSame(403, $http->get($this->baseUrl . self::GROUP_ENCOUNTER . 'new.php')->getStatusCode(), 'newGroupEncounter/new.php');
        $this->assertSame(403, $this->saveAttendance($http, $userToken, $saved['attendance'], $participant, 'Fixture stray')->getStatusCode(), 'group_attendance/save.php');
        $this->assertSame(403, $this->saveGroupEncounter($http, $userToken, $saved['form'], 'Fixture stray')->getStatusCode(), 'newGroupEncounter/save.php');
    }

    /**
     * The blank group encounter form takes the appointments permission from the forms registry.
     */
    #[Test]
    public function theGroupPageOffersAnEncounterOnlyToAUserWhoCanAddOne(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $group = $this->addGroup($admin, $token);

        foreach ([200 => self::FORM_PERMISSIONS, 403 => array_slice(self::FORM_PERMISSIONS, 1)] as $status => $permissions) {
            $username = $this->addUserHolding($admin, $token, 'write', [...$permissions, self::GROUPS, self::GROUP_LOG]);
            [$http, $userToken] = $this->signIn($username, self::CLINICIAN_PASSWORD);
            foreach (['groupDetails', 'groupParticipants'] as $method) {
                $page = $http->get($this->baseUrl . '/interface/therapy_groups/index.php', ['query' => [
                    'method' => $method, 'group_id' => $group, 'csrf_token_form' => $userToken,
                ]]);
                $this->assertSame(200, $page->getStatusCode(), $method);
                $this->assertSame($status === 200, str_contains((string)$page->getBody(), 'Add encounter'), $method . ' for a user the form answers with ' . $status);
            }
            $blank = $http->get($this->baseUrl . self::GROUP_ENCOUNTER . 'new.php');
            $this->assertSame($status, $blank->getStatusCode(), 'newGroupEncounter/new.php');
        }
    }

    #[Test]
    public function aGroupFormNeedsAnOpenGroup(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $participant = $this->addPatient($admin, $token);
        $saved = $this->addGroupWithForms($admin, $token, $participant);
        // Opening a patient closes the group.
        $patient = $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');

        $this->assertRefused($this->open($admin, self::ATTENDANCE . 'view.php', $saved['attendance']), 404, $saved['comment'], 'group_attendance/view.php');
        $this->assertSame(404, $this->open($admin, self::GROUP_ENCOUNTER . 'view.php', $saved['form'])->getStatusCode(), 'newGroupEncounter/view.php');
        $this->assertSame(404, $admin->get($this->baseUrl . self::GROUP_ENCOUNTER . 'new.php')->getStatusCode(), 'newGroupEncounter/new.php');
        $this->assertSame(404, $this->saveAttendance($admin, $token, '', $patient, 'Fixture stray')->getStatusCode(), 'group_attendance/save.php');
        $this->assertSame(404, $this->saveGroupEncounter($admin, $token, $saved['form'], 'Fixture stray')->getStatusCode(), 'newGroupEncounter/save.php');
    }

    #[Test]
    public function anAttendanceSaveNeedsTheFormsToken(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $participant = $this->addPatient($admin, $token);
        $saved = $this->addGroupWithForms($admin, $token, $participant);
        $page = $this->open($admin, self::ATTENDANCE . 'view.php', $saved['attendance']);
        $this->assertShows($page, 'name="csrf_token_form" value="' . $token . '"', 'the form posts the token');

        $this->saveAttendance($admin, '', $saved['attendance'], $participant, 'Fixture stray');
        $this->assertShows($this->open($admin, self::ATTENDANCE . 'view.php', $saved['attendance']), $saved['comment'], 'the attendance form is unchanged');
    }
}
