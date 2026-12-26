<?php

/**
 * A reserved layout column stays reserved when the posted id differs only by case.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\Common\Forms\LayoutReservedColumn;
use PHPUnit\Framework\TestCase;

final class LayoutReservedColumnTest extends TestCase
{
    public function testThePostedCaseStillNamesTheColumn(): void
    {
        $names = ['fname', 'DOB', 'providerID'];
        $this->assertTrue(LayoutReservedColumn::listed('FNAME', $names));
        $this->assertTrue(LayoutReservedColumn::listed('dob', $names));
        $this->assertTrue(LayoutReservedColumn::listed('providerid', $names));
        $this->assertFalse(LayoutReservedColumn::listed('fname_new', $names));
        $this->assertSame('fname', LayoutReservedColumn::canonical('FNAME', LayoutReservedColumn::forTable('patient_data')));
        $this->assertSame('DOB', LayoutReservedColumn::canonical('dob', LayoutReservedColumn::forTable('patient_data')));
        $this->assertNull(LayoutReservedColumn::canonical('fname_new', LayoutReservedColumn::forTable('patient_data')));
    }
}
