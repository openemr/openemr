<?php

/**
 * Portal-side telehealth requests act only as the signed-in patient: the request's values never
 * carry a staff user name or another pid, a patient has a role only in a session they are in, and a
 * patient opens the waiting room only for their own appointment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\TeleHealth;

use Comlink\OpenEMR\Modules\TeleHealthModule\Controller\TeleconferenceRoomController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The module's classes are not in the root composer.json autoload map (the
 * module manager registers them when the module is enabled), so the test
 * registers its own autoloader for them, as TeleconferenceRoomControllerRequestTokenTest does.
 */
final class TeleconferenceRoomControllerPatientRequestTest extends TestCase
{
    private const MODULE_PREFIX = 'Comlink\\OpenEMR\\Modules\\TeleHealthModule\\';

    private const SESSION = ['pc_eid' => '7', 'pid' => '5', 'pid_related' => '6', 'user_id' => '2'];

    /**
     * @codeCoverageIgnore Fixture wiring; runs before coverage attribution.
     */
    public static function setUpBeforeClass(): void
    {
        $moduleSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-comlink-telehealth/src/';
        if (!is_dir($moduleSrc)) {
            self::fail('Telehealth module source not found at ' . $moduleSrc);
        }
        spl_autoload_register(static function (string $class) use ($moduleSrc): void {
            if (!str_starts_with($class, self::MODULE_PREFIX)) {
                return;
            }
            $file = $moduleSrc . str_replace('\\', '/', substr($class, strlen(self::MODULE_PREFIX))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    public function testAPortalRequestNeverCarriesAStaffUserName(): void
    {
        $vars = TeleconferenceRoomController::portalQueryVars(
            ['action' => 'get_participant_list', 'pc_eid' => '7', 'authUser' => 'admin'],
            5,
            'token'
        );

        $this->assertArrayNotHasKey('authUser', $vars);
        $this->assertSame(['action' => 'get_participant_list', 'pc_eid' => '7', 'pid' => 5, 'csrf_token' => 'token'], $vars);
    }

    public function testAPortalRequestIsAlwaysForTheSignedInPatient(): void
    {
        $vars = TeleconferenceRoomController::portalQueryVars(['action' => 'x', 'pid' => '9'], 5, null);

        $this->assertSame(5, $vars['pid']);
        $this->assertSame('', $vars['csrf_token']);
    }

    /**
     * @return array<string, array{int, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function roleProvider(): array
    {
        return [
            'the session patient' => [5, 'patient'],
            'the related patient' => [6, 'patient_related'],
            'another patient' => [9, null],
            'no patient' => [0, null],
        ];
    }

    #[DataProvider('roleProvider')]
    public function testAPatientHasARoleOnlyInTheirOwnSession(int $pid, ?string $role): void
    {
        $this->assertSame($role, TeleconferenceRoomController::patientRoleInSession(self::SESSION, $pid));
    }

    /**
     * @return array<string, array{?array<string, string>, ?array<string, ?string>, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function launchProvider(): array
    {
        $appointment = ['pc_eid' => '7', 'pid' => '5'];
        return [
            'own appointment, no session yet' => [$appointment, null, 5, true],
            'own appointment with its session' => [$appointment, self::SESSION, 5, true],
            'related patient in the session' => [$appointment, self::SESSION, 6, true],
            'another patient, no session yet' => [$appointment, null, 9, false],
            'another patient with a session' => [$appointment, self::SESSION, 9, false],
            'no such appointment' => [null, null, 5, false],
            'the former patient of a reassigned appointment' => [['pc_eid' => '7', 'pid' => '9'], self::SESSION, 5, false],
            'the related patient of a reassigned appointment' => [['pc_eid' => '7', 'pid' => '9'], self::SESSION, 6, false],
            'the new patient of a reassigned appointment' => [['pc_eid' => '7', 'pid' => '9'], self::SESSION, 9, true],
            'no patient' => [$appointment, self::SESSION, 0, false],
        ];
    }

    /**
     * @param ?array<string, string> $appointment
     * @param ?array<string, ?string> $session
     */
    #[DataProvider('launchProvider')]
    public function testAPatientLaunchesOnlyTheirOwnAppointment(?array $appointment, ?array $session, int $pid, bool $allowed): void
    {
        $this->assertSame($allowed, TeleconferenceRoomController::patientMayLaunchAppointment($appointment, $session, $pid));
    }

    public function testASessionWithoutARelatedPatientGivesNoRoleForAnEmptyOne(): void
    {
        $session = ['pid' => '5', 'pid_related' => null];

        $this->assertNull(TeleconferenceRoomController::patientRoleInSession($session, 6));
        $this->assertSame('patient', TeleconferenceRoomController::patientRoleInSession($session, 5));
    }
}
