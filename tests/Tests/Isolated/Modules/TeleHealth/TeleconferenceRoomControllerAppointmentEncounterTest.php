<?php

/**
 * A provider's telehealth launch opens the appointment's encounter, or the one an existing
 * session keeps, only when the user holds the encounter's sensitivity.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\TeleHealth;

use Comlink\OpenEMR\Modules\TeleHealthModule\Controller\TeleconferenceRoomController;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Services\EncounterSensitivityLookupInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The module's classes are not in the root composer.json autoload map (the
 * module manager registers them when the module is enabled), so the test
 * registers its own autoloader for them, as TeleconferenceRoomControllerRequestTokenTest does.
 */
final class TeleconferenceRoomControllerAppointmentEncounterTest extends TestCase
{
    private const MODULE_PREFIX = 'Comlink\\OpenEMR\\Modules\\TeleHealthModule\\';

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

    /**
     * A guard whose user holds only the `normal` sensitivity, over patient 7's encounters 101
     * (`normal`), 102 (`high`) and 103 (none).
     */
    private function guard(): EncounterSensitivityGuard
    {
        $sensitivities = [101 => 'normal', 102 => 'high', 103 => ''];
        $encounters = $this->createStub(EncounterSensitivityLookupInterface::class);
        $encounters->method('getSensitivity')->willReturnCallback(
            static fn(int $pid, int $encounter): ?string => $pid === 7 ? ($sensitivities[$encounter] ?? null) : null,
        );
        return new EncounterSensitivityGuard(
            $encounters,
            static fn(string $sensitivity): bool => $sensitivity === 'normal',
            static fn(): ?int => null,
        );
    }

    /**
     * @return array<string, array{mixed, mixed, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function encounterProvider(): array
    {
        return [
            'no encounter yet' => ['7', null, true],
            'a sensitivity the user holds' => ['7', ['eid' => '101'], true],
            'a sensitivity the user lacks' => ['7', ['eid' => '102'], false],
            'no sensitivity' => ['7', ['eid' => 103], true],
            'another patient\'s encounter' => ['8', ['eid' => '101'], false],
            'an appointment with no patient' => ['0', ['eid' => '101'], false],
            'an appointment with no patient and no encounter yet' => ['0', null, false],
            'an empty patient id and no encounter yet' => ['', null, false],
            'a patient id that is not an id' => ['7abc', ['eid' => '101'], false],
            'an encounter with no id' => ['7', [], false],
            'an encounter that is not a row' => ['7', '101', false],
        ];
    }

    #[DataProvider('encounterProvider')]
    public function testTheLaunchOpensTheEncounterOnlyWithItsSensitivity(mixed $pid, mixed $encounter, bool $allowed): void
    {
        $this->assertSame(
            $allowed,
            TeleconferenceRoomController::mayOpenAppointmentEncounter($this->guard(), $pid, $encounter),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sessionProvider(): array
    {
        return [
            'a sensitivity the user holds' => [['pid' => '7', 'encounter' => '101'], true],
            'a sensitivity the user lacks' => [['pid' => '7', 'encounter' => '102'], false],
            'no sensitivity' => [['pid' => 7, 'encounter' => 103], true],
            'another patient\'s encounter' => [['pid' => '8', 'encounter' => '101'], false],
            'a session with no patient' => [['pid' => '0', 'encounter' => '101'], false],
            'a session with no encounter' => [['pid' => '7', 'encounter' => '0'], false],
            'a session missing its encounter' => [['pid' => '7'], false],
            'an encounter that is not an id' => [['pid' => '7', 'encounter' => '101abc'], false],
        ];
    }

    /**
     * @param array<string, mixed> $session
     */
    #[DataProvider('sessionProvider')]
    public function testAReusedSessionOpensItsEncounterOnlyWithItsSensitivity(array $session, bool $allowed): void
    {
        $this->assertSame(
            $allowed,
            TeleconferenceRoomController::mayOpenSessionEncounter($this->guard(), $session),
        );
    }

    public function testALaunchWithNoSessionYetIsNotRefused(): void
    {
        $this->expectNotToPerformAssertions();
        TeleconferenceRoomController::requireMayOpenSessionEncounter($this->guard(), null);
    }

    public function testASessionWhoseEncounterTheUserMayOpenIsNotRefused(): void
    {
        $this->expectNotToPerformAssertions();
        TeleconferenceRoomController::requireMayOpenSessionEncounter($this->guard(), ['pid' => '7', 'encounter' => '101']);
    }

    public function testASessionWhoseEncounterTheUserMayNotOpenIsRefused(): void
    {
        $this->expectException(AccessDeniedException::class);
        TeleconferenceRoomController::requireMayOpenSessionEncounter($this->guard(), ['pid' => '7', 'encounter' => '102']);
    }

    /**
     * @return array<string, array{array<string, mixed>|null, mixed, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sessionMoveProvider(): array
    {
        return [
            'no session yet' => [null, '7', false],
            'the appointment\'s patient' => [['pid' => '7'], '7', false],
            'the same patient as an int' => [['pid' => 7], '7', false],
            'another patient' => [['pid' => '8'], '7', true],
            'a session with no patient' => [[], '7', true],
        ];
    }

    /**
     * @param array<string, mixed>|null $session
     */
    #[DataProvider('sessionMoveProvider')]
    public function testASessionMovesOnlyWhenItBelongsToAnotherPatient(?array $session, mixed $pid, bool $moves): void
    {
        $this->assertSame($moves, TeleconferenceRoomController::sessionMovesToPatient($session, $pid));
    }
}
