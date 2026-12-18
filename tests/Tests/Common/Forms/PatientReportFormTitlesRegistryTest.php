<?php

/**
 * Registry lookups for historical patient report titles.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Common\Forms;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\PatientReportFormTitles;
use PHPUnit\Framework\TestCase;

final class PatientReportFormTitlesRegistryTest extends TestCase
{
    public function testDisabledFormsKeepTheirNicknameOnlyWhenTheDirectoryIsUnambiguous(): void
    {
        $directory = 'report_' . bin2hex(random_bytes(8));
        $shared = $directory . '_shared';
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO registry (
                directory, name, nickname, state, patient_encounter
            ) VALUES
            (?, 'SOAP', 'Progress note', 0, 1),
            (?, 'SOAP', 'Previous label', 0, 1),
            (?, 'SOAP', 'Current label', 1, 1)
            SQL,
            [$directory, $shared, $shared]
        );
        try {
            $titles = PatientReportFormTitles::fromRegistry();
            self::assertSame('Progress note', $titles->title($directory, 'SOAP'));
            self::assertSame('SOAP', $titles->title($shared, 'SOAP'));
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM registry WHERE directory IN (?, ?)', [$directory, $shared]);
        }
    }

    public function testRegistryReadFailurePreservesStoredFormTitles(): void
    {
        // Hide the registry columns on this connection only.
        QueryUtils::sqlStatementThrowException('CREATE TEMPORARY TABLE registry (id INT)', noLog: true);
        try {
            $titles = PatientReportFormTitles::fromRegistry();
            self::assertSame('SOAP', $titles->title('soap', 'SOAP'));
            self::assertSame('Home visit', $titles->title('newpatient', 'Home visit'));
        } finally {
            QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE registry', noLog: true);
        }
    }
}
