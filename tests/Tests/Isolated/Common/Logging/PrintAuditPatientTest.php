<?php

/**
 * Which patient a print audit row may name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use OpenEMR\Common\Logging\PrintAuditPatient;
use PHPUnit\Framework\TestCase;

class PrintAuditPatientTest extends TestCase
{
    public function testTheSessionPatientIsKept(): void
    {
        $this->assertSame(7, PrintAuditPatient::accept(7, 7, false));
    }

    public function testADifferentPatientIsNotSubstituted(): void
    {
        $this->assertSame(8, PrintAuditPatient::accept(7, 8, true));
        $this->assertNull(PrintAuditPatient::accept(8, 7, false));
    }

    public function testAnAuthorizedChartIsNamedWhenTheSessionHasNone(): void
    {
        $this->assertNull(PrintAuditPatient::accept(0, 8, true));
    }

    public function testAnUnauthorizedChartIsLeftBlank(): void
    {
        $this->assertNull(PrintAuditPatient::accept(0, 8, false));
        $this->assertNull(PrintAuditPatient::accept(0, 0, true));
    }

    public function testAnEmptyPostedPatientIsZero(): void
    {
        $this->assertSame(0, PrintAuditPatient::postedId(''));
        $this->assertSame(0, PrintAuditPatient::postedId(null));
        $this->assertSame(0, PrintAuditPatient::postedId('0'));
        $this->assertSame(0, PrintAuditPatient::postedId([]));
        $this->assertSame(12, PrintAuditPatient::postedId('12'));
        $this->assertSame(12, PrintAuditPatient::postedId(12));
        $this->assertSame(0, PrintAuditPatient::postedId('999999999999999999999999'));
    }
}
