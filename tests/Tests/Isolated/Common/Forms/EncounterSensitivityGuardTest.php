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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EncounterSensitivityGuardTest extends TestCase
{
    /**
     * A guard whose user holds only the `normal` sensitivity, over one patient's encounters.
     *
     * @param array<int, ?string> $sensitivities sensitivity by encounter of patient 7
     */
    private static function guard(array $sensitivities): EncounterSensitivityGuard
    {
        return new EncounterSensitivityGuard(
            static fn(string $sensitivity): bool => $sensitivity === 'normal',
            static fn(int $pid, int $encounter): ?string => $pid === 7 ? ($sensitivities[$encounter] ?? null) : null,
        );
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
            'an empty sensitivity' => [104, true],
            'an encounter the patient does not have' => [999, true],
        ];
    }

    #[Test]
    #[DataProvider('encounterProvider')]
    public function itAllowsAnEncounterOnlyWhenTheUserHoldsItsSensitivity(int $encounter, bool $allowed): void
    {
        $guard = self::guard([101 => 'normal', 102 => 'high', 103 => null, 104 => '']);

        $this->assertSame($allowed, $guard->mayOpen(7, $encounter));
    }

    #[Test]
    public function itNeedsNoLookupWithoutAnEncounter(): void
    {
        $guard = new EncounterSensitivityGuard(
            static fn(string $sensitivity): bool => false,
            static function (int $pid, int $encounter): ?string {
                throw new \LogicException('no lookup expected');
            },
        );

        $this->assertTrue($guard->mayOpen(7, 0));
    }

    #[Test]
    public function itFailsClosedWhenTheLookupFails(): void
    {
        $guard = new EncounterSensitivityGuard(
            static fn(string $sensitivity): bool => true,
            static function (int $pid, int $encounter): ?string {
                throw new \RuntimeException('Encounter sensitivity lookup failed');
            },
        );

        $this->expectException(\RuntimeException::class);
        $guard->mayOpen(7, 101);
    }
}
