<?php

/**
 * Isolated tests for the Patient Flags card's form handler.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\PatientFile;

use OpenEMR\Controllers\Interface\PatientFile\PatientFlagsCardController;
use OpenEMR\Patient\Cards\PatientFlagsViewCard;
use OpenEMR\Services\PatientFlags\PatientFlagRefusal;
use OpenEMR\Tests\Isolated\Services\PatientFlags\FakePatientFlagService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
class PatientFlagsCardControllerTest extends TestCase
{
    private const PID = 42;
    private const USER_ID = 7;

    private FakePatientFlagService $service;
    private PatientFlagsCardController $controller;

    protected function setUp(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('pid', (string) self::PID);
        $session->set('authUserID', self::USER_ID);
        $this->service = new FakePatientFlagService();
        $this->controller = new PatientFlagsCardController($this->service, $session, new NullLogger());
    }

    #[Test]
    public function aPostedAnswerIsSetForTheOpenPatient(): void
    {
        $result = $this->controller->apply(self::post(['option_id' => '11', 'note' => ' Signed ']));

        $this->assertSame([PatientFlagsViewCard::QUERY_SAVED => 1], $result);
        [$change, $userId] = $this->service->changes[0];
        $this->assertSame(self::PID, $change->pid->value);
        $this->assertSame(1, $change->definitionId->value);
        $this->assertSame(11, $change->optionId?->value);
        $this->assertSame('Signed', $change->note);
        $this->assertSame(self::USER_ID, $userId->value);
    }

    #[Test]
    public function aBlankAnswerClearsTheFlag(): void
    {
        $this->controller->apply(self::post(['option_id' => '']));

        $this->assertNull($this->service->changes[0][0]->optionId);
    }

    #[Test]
    public function aFormForAPatientNoLongerOpenReloadsTheOpenOne(): void
    {
        $result = $this->controller->apply(self::post(['pid' => '43', 'option_id' => '11']));

        $this->assertSame(
            [
                PatientFlagsCardController::QUERY_SET_PID => self::PID,
                PatientFlagsViewCard::QUERY_ERROR => PatientFlagsViewCard::ERROR_PATIENT_CHANGED,
            ],
            $result,
            'set_pid reloads the open patient, so the patient header follows the chart'
        );
        $this->assertSame([], $this->service->changes);
    }

    #[Test]
    public function aMissingPatientIsRefused(): void
    {
        $result = $this->controller->apply(self::post(['pid' => '0', 'option_id' => '11']));

        $this->assertSame([PatientFlagsViewCard::QUERY_ERROR => 'PatientNotFound'], $result);
        $this->assertSame([], $this->service->changes);
    }

    #[Test]
    public function aMalformedAnswerIsRefused(): void
    {
        $result = $this->controller->apply(self::post(['option_id' => 'yes']));

        $this->assertSame('AnswerNotOffered', $result[PatientFlagsViewCard::QUERY_ERROR] ?? null);
        $this->assertSame(0, $result[PatientFlagsViewCard::QUERY_OPTION] ?? null);
    }

    #[Test]
    public function aMissingFlagIsRefused(): void
    {
        $result = $this->controller->apply(self::post(['definition_id' => '0']));

        $this->assertSame('FlagNotFound', $result[PatientFlagsViewCard::QUERY_ERROR] ?? null);
    }

    #[Test]
    public function theServicesRefusalIsSentBack(): void
    {
        $this->service->refuseWith = PatientFlagRefusal::ReasonRequired;

        $result = $this->controller->apply(self::post(['option_id' => '11', 'note' => 'Private detail']));

        $this->assertSame(
            [PatientFlagsViewCard::QUERY_ERROR => 'ReasonRequired', PatientFlagsViewCard::QUERY_FLAG => 1, PatientFlagsViewCard::QUERY_OPTION => 11],
            $result,
            'the answer goes back so the form reopens on it; the reason stays out of the URL'
        );
    }

    #[Test]
    public function aChangeSavedButNotAnnouncedShowsAsSavedWithAWarning(): void
    {
        $this->service->failToAnnounce = true;

        $result = $this->controller->apply(self::post(['option_id' => '11']));

        $this->assertCount(1, $this->service->changes);
        $this->assertSame(
            [PatientFlagsViewCard::QUERY_SAVED => 1, PatientFlagsViewCard::QUERY_ERROR => PatientFlagsViewCard::ERROR_NOT_ANNOUNCED],
            $result,
            'saved, not SaveFailed, and the form stays closed'
        );
    }

    #[Test]
    public function aGetGoesBackToTheDashboard(): void
    {
        $response = $this->controller->handle(Request::create('/', 'GET'));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(PatientFlagsCardController::DASHBOARD, $response->getTargetUrl());
        $this->assertSame([], $this->service->changes);
    }

    /**
     * @param array<string, string> $values
     * @return InputBag<string>
     */
    private static function post(array $values): InputBag
    {
        return Request::create('/', 'POST', $values + ['pid' => (string) self::PID, 'definition_id' => '1', 'note' => ''])->request;
    }
}
