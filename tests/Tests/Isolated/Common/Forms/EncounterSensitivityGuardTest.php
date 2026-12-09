<?php

/**
 * Isolated tests for EncounterSensitivityGuard::mayOpen(), which decides whether the user may
 * see an encounter from its sensitivity and the user's sensitivity permissions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Services\EncounterSensitivityLookupInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EncounterSensitivityGuardTest extends TestCase
{
    /**
     * A guard whose user holds only the `normal` sensitivity, over one patient's encounters.
     *
     * @param array<int, string> $sensitivities sensitivity by encounter of patient 7; '' for none
     */
    private function guard(array $sensitivities): EncounterSensitivityGuard
    {
        $encounters = $this->createStub(EncounterSensitivityLookupInterface::class);
        $encounters->method('getSensitivity')->willReturnCallback(
            static fn(int $pid, int $encounter): ?string => $pid === 7 ? ($sensitivities[$encounter] ?? null) : null,
        );
        return new EncounterSensitivityGuard($encounters, static fn(string $sensitivity): bool => $sensitivity === 'normal');
    }

    /**
     * @return array<string, array{int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function encounterProvider(): array
    {
        return [
            'a sensitivity the user holds' => [101, true],
            'a sensitivity the user lacks' => [102, false],
            'no sensitivity' => [103, true],
            'an encounter the patient does not have' => [999, false],
        ];
    }

    #[Test]
    #[DataProvider('encounterProvider')]
    public function itAllowsAnEncounterOnlyWhenTheUserHoldsItsSensitivity(int $encounter, bool $allowed): void
    {
        $guard = $this->guard([101 => 'normal', 102 => 'high', 103 => '']);

        $this->assertSame($allowed, $guard->mayOpen(7, $encounter));
    }

    #[Test]
    public function itRefusesAnotherPatientsEncounter(): void
    {
        $guard = $this->guard([103 => '']);

        $this->assertTrue($guard->mayOpen(7, 103));
        $this->assertFalse($guard->mayOpen(8, 103));
    }

    /**
     * @return array<string, array{int, ?int, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formProvider(): array
    {
        return [
            'an existing form in an encounter the user may see' => [5, 103, 102, true],
            'an existing form in an encounter the user may not see' => [5, 102, 103, false],
            'an existing form with no encounter' => [5, null, 103, false],
            'a new form in an encounter the user may see' => [0, null, 103, true],
            'a new form in an encounter the user may not see' => [0, null, 102, false],
        ];
    }

    #[Test]
    #[DataProvider('formProvider')]
    public function itChecksTheEncounterThatHoldsTheForm(int $formId, ?int $formEncounter, int $sessionEncounter, bool $allowed): void
    {
        $guard = $this->guard([102 => 'high', 103 => '']);

        $this->assertSame($allowed, $guard->mayOpenForm(7, $formId, $formEncounter, $sessionEncounter));
    }

    #[Test]
    public function itNeedsNoLookupWithoutAnEncounter(): void
    {
        $encounters = $this->createMock(EncounterSensitivityLookupInterface::class);
        $encounters->expects($this->never())->method('getSensitivity');
        $guard = new EncounterSensitivityGuard($encounters, static fn(string $sensitivity): bool => false);

        $this->assertTrue($guard->mayOpen(7, 0));
    }

    #[Test]
    public function itFailsClosedWhenTheLookupFails(): void
    {
        $encounters = $this->createStub(EncounterSensitivityLookupInterface::class);
        $encounters->method('getSensitivity')->willThrowException(new \RuntimeException('Encounter sensitivity lookup failed'));
        $guard = new EncounterSensitivityGuard($encounters, static fn(string $sensitivity): bool => true);

        $this->expectException(\RuntimeException::class);
        $guard->mayOpen(7, 101);
    }
}
