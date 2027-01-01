<?php

/**
 * The deprecated insurance lookups in library/patient.inc.php announce it before they query.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\library;

require_once __DIR__ . '/../../../../library/patient.inc.php';

use ErrorException;
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use PHPUnit\Framework\TestCase;

/**
 * @deprecated since 8.7.0; delete this test along with the three functions.
 */
final class PatientIncInsuranceDeprecationTest extends TestCase
{
    private DeprecationMode $originalMode;

    protected function setUp(): void
    {
        $this->originalMode = Deprecation::$mode;
        Deprecation::$mode = DeprecationMode::Error;
    }

    protected function tearDown(): void
    {
        Deprecation::$mode = $this->originalMode;
    }

    public function testGetInsuranceDataNamesItsReplacements(): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated: getInsuranceData() is deprecated; use ' . \OpenEMR\Services\Insurance\PoliciesOnDay::class . '::read() or InsuranceService::getNewestPolicy().');

        getInsuranceData(1);
    }

    public function testGetInsuranceDataByDateNamesItsReplacement(): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated: getInsuranceDataByDate() is deprecated; use ' . \OpenEMR\Services\Insurance\PoliciesOnDay::class . '::read().');

        getInsuranceDataByDate(1, '2026-06-01', 'primary');
    }

    public function testGetInsuranceDataNewNamesItsReplacement(): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Deprecated: getInsuranceDataNew() is deprecated; use InsuranceService::getPoliciesOrganizedByTypeForPatientPid().');

        getInsuranceDataNew(1);
    }
}
