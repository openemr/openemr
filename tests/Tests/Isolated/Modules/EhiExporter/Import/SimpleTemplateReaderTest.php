<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import;

use OpenEMR\Modules\EhiExporter\Import\Source\CsvOptions;
use OpenEMR\Modules\EhiExporter\Import\Source\SimpleTemplateReader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class SimpleTemplateReaderTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ModuleAutoloader::register();
    }

    public function testMapsPatientTemplateColumnsToEhiPatientDataRows(): void
    {
        $reader = new SimpleTemplateReader(
            "source_id,first_name,middle_name,last_name,date_of_birth,sex,email\n"
            . "PATIENT-001,Ada,,Lovelace,1815-12-10,Female,ada@example.invalid\n"
        );

        self::assertSame(['patient_data'], $reader->tables());
        self::assertTrue($reader->has('patient_data'));
        self::assertFalse($reader->has('insurance_companies'));
        self::assertSame(
            ['pid', 'fname', 'mname', 'lname', 'DOB', 'sex', 'email'],
            $reader->columns('patient_data')
        );

        $rows = iterator_to_array($reader->rows('patient_data'), false);
        self::assertCount(1, $rows);
        self::assertSame(2, $rows[0]->line);
        self::assertSame('PATIENT-001', $rows[0]->value('pid'));
        self::assertSame('Ada', $rows[0]->value('fname'));
        self::assertNull($rows[0]->value('mname'));
        self::assertSame('Lovelace', $rows[0]->value('lname'));
        self::assertSame('1815-12-10', $rows[0]->value('DOB'));
        self::assertSame('Female', $rows[0]->value('sex'));
        self::assertSame('ada@example.invalid', $rows[0]->value('email'));
    }

    public function testRejectsMissingRequiredColumns(): void
    {
        $reader = new SimpleTemplateReader("source_id,first_name,last_name\n1,Ada,Lovelace\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('missing required column(s): date_of_birth, sex');
        $reader->columns('patient_data');
    }

    public function testRejectsUnknownColumnsInsteadOfSilentlyDroppingThem(): void
    {
        $reader = new SimpleTemplateReader(
            "source_id,first_name,last_name,date_of_birth,sex,insurance_number\n"
            . "1,Ada,Lovelace,1815-12-10,Female,ABC\n"
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown patient template column(s): insurance_number');
        $reader->columns('patient_data');
    }

    public function testRejectsDuplicateColumnsAfterNormalizingHeaderNames(): void
    {
        $reader = new SimpleTemplateReader(
            "source_id,first_name,First_Name,last_name,date_of_birth,sex\n"
            . "1,Ada,Augusta,Lovelace,1815-12-10,Female\n"
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicate column names');
        $reader->columns('patient_data');
    }

    public function testSupportsUtf8BomAndCustomDelimiter(): void
    {
        $reader = new SimpleTemplateReader(
            "\xEF\xBB\xBFsource_id;first_name;last_name;date_of_birth;sex\n"
            . "1;Ada;Lovelace;1815-12-10;Female\n",
            new CsvOptions(';')
        );

        $rows = iterator_to_array($reader->rows('patient_data'), false);
        self::assertSame('Ada', $rows[0]->value('fname'));
    }

    public function testSkipsCompletelyBlankLinesButKeepsPartiallyFilledRows(): void
    {
        $reader = new SimpleTemplateReader(
            "source_id,first_name,last_name,date_of_birth,sex\n"
            . "1,Ada,Lovelace,1815-12-10,Female\n"
            . ",,,,\n"
            . "2,Grace,,1906-12-09,Female\n"
        );

        $rows = iterator_to_array($reader->rows('patient_data'), false);
        self::assertCount(2, $rows);
        self::assertSame('1', $rows[0]->value('pid'));
        self::assertSame('2', $rows[1]->value('pid'));
        self::assertNull($rows[1]->value('lname'));
    }

    public function testHashChangesWhenTheTemplateChanges(): void
    {
        $first = new SimpleTemplateReader(
            "source_id,first_name,last_name,date_of_birth,sex\n1,Ada,Lovelace,1815-12-10,Female\n"
        );
        $same = new SimpleTemplateReader(
            "source_id,first_name,last_name,date_of_birth,sex\n1,Ada,Lovelace,1815-12-10,Female\n"
        );
        $changed = new SimpleTemplateReader(
            "source_id,first_name,last_name,date_of_birth,sex\n1,Grace,Hopper,1906-12-09,Female\n"
        );

        self::assertSame($first->hash(['patient_data']), $same->hash(['patient_data']));
        self::assertNotSame($first->hash(['patient_data']), $changed->hash(['patient_data']));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first->hash(['patient_data']));
    }

    public function testRejectsAnUnknownTable(): void
    {
        $reader = new SimpleTemplateReader(
            "source_id,first_name,last_name,date_of_birth,sex\n1,Ada,Lovelace,1815-12-10,Female\n"
        );

        $this->expectException(\InvalidArgumentException::class);
        $reader->columns('insurance_companies');
    }
}
