<?php

/**
 * An appointment's reasons: how they are split, ordered and matched with their codes, and which text
 * an encounter or document gets from them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2027 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment;

use OpenEMR\Appointment\AppointmentReason;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;

final class AppointmentReasonTest extends TestCase
{
    private const LIST_CODES = [
        'diabetes' => 'SNOMED-CT:73211009',
        'fever' => 'SNOMED-CT:386661006',
        'form review' => '',
    ];

    private bool $disableTranslation;

    protected function setUp(): void
    {
        $this->disableTranslation = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->disableTranslation);
    }

    #[DataProvider('texts')]
    public function testReasonsKeepTheirOrderAndTheirCodesPlace(string $posted, string $text, string $codes): void
    {
        $reason = AppointmentReason::fromText($posted, new AppointmentReason(), self::LIST_CODES);

        $this->assertSame($text, $reason->text);
        $this->assertSame($codes, $reason->codes);
        $this->assertSame($text, AppointmentReason::normalize($posted));
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function texts(): array
    {
        return [
            'none' => ['', '', ''],
            'only separators' => [' ; ;', '', ''],
            'one from the list' => ['Fever', 'Fever', 'SNOMED-CT:386661006'],
            'not alphabetical' => ['Fever; Diabetes', 'Fever; Diabetes', 'SNOMED-CT:386661006;SNOMED-CT:73211009'],
            'typed only' => ['Knee gave way', 'Knee gave way', ''],
            'typed between picked' => ['Fever;My knee;Diabetes', 'Fever; My knee; Diabetes', 'SNOMED-CT:386661006;;SNOMED-CT:73211009'],
            'on the list without a code' => ['Form review; Fever', 'Form review; Fever', ';SNOMED-CT:386661006'],
            'typed in another case' => ['fever', 'fever', 'SNOMED-CT:386661006'],
            'twice' => ['Fever; Diabetes; FEVER', 'Fever; Diabetes', 'SNOMED-CT:386661006;SNOMED-CT:73211009'],
            'lines and spaces' => ["  My \r\n  knee  ;Fever ", 'My knee; Fever', ';SNOMED-CT:386661006'],
            'a no-break space' => ["Form\u{a0}review;\u{a0}Fever\u{a0}", 'Form review; Fever', ';SNOMED-CT:386661006'],
            'not valid UTF-8' => ["Fever; a\xff", 'Fever; a?', 'SNOMED-CT:386661006;'],
            'a number' => ['12', '12', ''],
        ];
    }

    public function testAReasonAlreadySavedKeepsItsCode(): void
    {
        $stored = new AppointmentReason('Old title; Fever; Typed', 'SNOMED-CT:1;SNOMED-CT:2;');

        $reason = AppointmentReason::fromText('Diabetes; Typed; Fever; Old title', $stored, self::LIST_CODES);

        $this->assertSame('SNOMED-CT:73211009;;SNOMED-CT:2;SNOMED-CT:1', $reason->codes);
    }

    public function testTooLongForEitherColumn(): void
    {
        $this->assertFalse((new AppointmentReason(str_repeat('é', 255), str_repeat('1', 255)))->isTooLong());
        $this->assertTrue((new AppointmentReason(str_repeat('a', 256)))->isTooLong());
        $this->assertTrue((new AppointmentReason('a', str_repeat('1', 256)))->isTooLong());
    }

    public function testNothingIsPostedWithoutTheFieldOrTheSetting(): void
    {
        $this->assertNull(AppointmentReason::posted(new ParameterBag(['form_comments' => 'x']), true, 0));
        $this->assertNull(AppointmentReason::posted(new ParameterBag(['form_reason' => 'Fever']), false, 0));
    }

    #[DataProvider('chiefComplaints')]
    public function testTheChiefComplaintIsTheEncountersOwnReasonFirst(?string $encounter, ?string $appointment, string $expected): void
    {
        $this->assertSame($expected, AppointmentReason::chiefComplaint($encounter, [
            ['pid' => '13', 'pc_reason' => "Another patient's"],
            ['pid' => '12', 'pc_reason' => null],
            ['pid' => '12', 'pc_reason' => $appointment],
        ], 12));
    }

    /**
     * @return array<string, array{?string, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function chiefComplaints(): array
    {
        return [
            'changed by the provider' => ['Chest pain', 'Fever', 'Chest pain'],
            'never given' => [AppointmentReason::DEFAULT_VISIT_REASON, 'Fever', 'Fever'],
            'blank' => ['', 'Fever', 'Fever'],
            'neither' => [AppointmentReason::DEFAULT_VISIT_REASON, null, AppointmentReason::DEFAULT_VISIT_REASON],
            'no reason at all' => [null, null, ''],
        ];
    }
}
