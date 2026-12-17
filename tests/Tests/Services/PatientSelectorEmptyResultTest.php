<?php

/**
 * The standalone patient selector needs a total even when a search page is empty.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../library/patient.inc.php';

final class PatientSelectorEmptyResultTest extends TestCase
{
    public static function searches(): iterable
    {
        yield 'date of birth' => ['getPatientDOB', '2000-04-20', '2000-04-21'];
        yield 'SSN' => ['getPatientSSN', '000-00-0001', '000-00-0002'];
        yield 'phone' => ['getPatientPhone', '555-0101', '555-0102'];
        yield 'any demographic' => ['getByPatientDemographics', 'Example', 'Absent'];
        yield 'selected demographic' => ['getByPatientDemographicsFilter', 'Example', 'Absent'];
    }

    #[DataProvider('searches')]
    public function testEmptyResultsAndPastLastPage(string $function, string $match, string $miss): void
    {
        $globals = OEGlobalsBag::getInstance();
        $prior = $globals->get('PATIENT_INC_COUNT');
        $hadCount = $globals->has('PATIENT_INC_COUNT');
        $priorRestriction = $globals->get('pt_restrict_field');
        $hadRestriction = $globals->has('pt_restrict_field');
        try {
            QueryUtils::sqlStatementThrowException(
                'CREATE TEMPORARY TABLE patient_data (pid INT, DOB DATE, ss VARCHAR(20), phone_home VARCHAR(20), lname VARCHAR(40))'
            );
            QueryUtils::sqlStatementThrowException(
                'CREATE TEMPORARY TABLE layout_options (form_id VARCHAR(8), field_id VARCHAR(32), uor INT)'
            );
            QueryUtils::clearSchemaCache();
            QueryUtils::sqlStatementThrowException("INSERT INTO layout_options VALUES ('DEM', 'lname', 1)");
            QueryUtils::sqlStatementThrowException("INSERT INTO patient_data VALUES (1, '2000-04-20', '000-00-0001', '555-0101', 'Example')");
            $globals->set('pt_restrict_field', '');
            $search = static function (string $term, int|string $limit, int $offset = 0) use ($function): mixed {
                if ($function === 'getByPatientDemographicsFilter') {
                    return getByPatientDemographicsFilter('lname', $term, 'pid', 'pid', $limit, $offset);
                }
                return $function($term, 'pid', 'pid', $limit, $offset);
            };

            $globals->remove('PATIENT_INC_COUNT');
            self::assertSame([], $search($miss, 10));
            self::assertSame('0', (string) $globals->get('PATIENT_INC_COUNT'));

            self::assertCount(1, $search($match, 1));
            self::assertSame([], $search($match, 1, 1));
            self::assertSame('1', (string) $globals->get('PATIENT_INC_COUNT'));

            self::assertSame([], $search($miss, 'all'));
            self::assertSame(0, $globals->get('PATIENT_INC_COUNT'));
        } finally {
            QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE IF EXISTS layout_options, patient_data');
            QueryUtils::clearSchemaCache();
            if ($hadCount) {
                $globals->set('PATIENT_INC_COUNT', $prior);
            } else {
                $globals->remove('PATIENT_INC_COUNT');
            }
            if ($hadRestriction) {
                $globals->set('pt_restrict_field', $priorRestriction);
            } else {
                $globals->remove('pt_restrict_field');
            }
        }
    }
}
