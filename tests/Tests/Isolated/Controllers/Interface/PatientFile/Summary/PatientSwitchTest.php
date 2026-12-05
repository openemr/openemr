<?php

/**
 * Isolated tests for PatientSwitch, the data PatientCardPage.showSwitchedPatient reads.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\PatientFile\Summary;

use OpenEMR\Controllers\Interface\PatientFile\Summary\PatientSwitch;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class PatientSwitchTest extends TestCase
{
    #[Test]
    public function encodesTheKeysTheScriptReads(): void
    {
        $switch = new PatientSwitch(
            15,
            'Jane Doe',
            'P-15',
            ' DOB: 01/02/1960 Age: 66',
            false,
            [['id' => 7, 'date' => '11/30/2026', 'category' => 'Office Visit']],
            ['id' => 7, 'date' => '11/30/2026'],
        );

        self::assertSame(
            '{"pid":15,"name":"Jane Doe","pubpid":"P-15","dobLabel":" DOB: 01\/02\/1960 Age: 66","hasPicture":false,'
            . '"encounters":[{"id":7,"date":"11\/30\/2026","category":"Office Visit"}],'
            . '"encounter":{"id":7,"date":"11\/30\/2026"}}',
            json_encode($switch, JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    public function encodesNoEncounterAsNull(): void
    {
        $switch = new PatientSwitch(15, 'Jane Doe', 'P-15', '', true, [], null);

        self::assertStringEndsWith('"encounters":[],"encounter":null}', json_encode($switch, JSON_THROW_ON_ERROR));
    }
}
