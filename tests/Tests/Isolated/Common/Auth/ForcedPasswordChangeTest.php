<?php

/**
 * ForcedPasswordChange: which value an Edit User save writes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\ForcedPasswordChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ForcedPasswordChangeTest extends TestCase
{
    #[DataProvider('editUserChoiceCases')]
    public function testEditUserChoice(string $shown, string $posted, bool $withReset, ?bool $expected): void
    {
        $this->assertSame($expected, ForcedPasswordChange::editUserChoice($shown, $posted, $withReset));
    }

    /**
     * @return array<string, array{string, string, bool, ?bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function editUserChoiceCases(): array
    {
        return [
            'no checkbox on the form' => ['', '1', true, null],
            'unchanged and unticked' => ['0', '', false, null],
            'unchanged and ticked' => ['1', '1', false, null],
            'ticked by the administrator' => ['0', '1', false, true],
            'unticked by the administrator' => ['1', '', false, false],
            'ticked with a reset, unchanged' => ['1', '1', true, true],
            'ticked with a reset' => ['0', '1', true, true],
            'unticked with a reset' => ['1', '', true, false],
            'left unticked with a reset' => ['0', '', true, null],
        ];
    }

    #[DataProvider('isSetCases')]
    public function testIsSet(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, ForcedPasswordChange::isSet($value));
    }

    /**
     * @return array<string, array{mixed, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function isSetCases(): array
    {
        return [
            'string one' => ['1', true],
            'integer one' => [1, true],
            'string zero' => ['0', false],
            'null' => [null, false],
            'not a number' => ['yes', false],
        ];
    }
}
