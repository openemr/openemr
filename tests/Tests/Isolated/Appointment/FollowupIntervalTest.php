<?php

/**
 * Isolated FollowupInterval Test
 *
 * Reading the follow-up interval from the appointment editor's posted form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment;

use OpenEMR\Appointment\FollowupInterval;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;

class FollowupIntervalTest extends TestCase
{
    /**
     * @param array<string, string> $form
     */
    #[DataProvider('forms')]
    public function testReadsTheIntervalFromTheForm(array $form, ?string $expected): void
    {
        $this->assertSame($expected, FollowupInterval::posted(new ParameterBag($form)));
    }

    /**
     * @return array<string, array{array<string, string>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function forms(): array
    {
        return [
            'as typed' => [['form_action' => 'save', 'form_followup_interval' => ' r/s 2 wks of 5 wks '], 'r/s 2 wks of 5 wks'],
            'zero is text too' => [['form_action' => 'save', 'form_followup_interval' => '0'], '0'],
            'cleared' => [['form_action' => 'save', 'form_followup_interval' => '  '], ''],
            'no such field, so it is left alone' => [['form_action' => 'save'], null],
            'a duplicate saves what the field shows' => [['form_action' => 'duplicate', 'form_followup_interval' => '4 wks'], '4 wks'],
            'as long as the column holds, in characters' => [
                ['form_action' => 'save', 'form_followup_interval' => ' ' . str_repeat('é', 64) . ' '],
                str_repeat('é', 64),
            ],
        ];
    }

    public function testOneTooLongIsRefusedNotCut(): void
    {
        $form = new ParameterBag(['form_action' => 'save', 'form_followup_interval' => str_repeat('é', 65)]);

        $this->assertTrue(FollowupInterval::isTooLong($form));
        $this->expectException(\DomainException::class);
        FollowupInterval::posted($form);
    }

    public function testNoneMissingOrWithinTheColumnIsTooLong(): void
    {
        $this->assertFalse(FollowupInterval::isTooLong(new ParameterBag(['form_action' => 'save'])));
        $this->assertFalse(FollowupInterval::isTooLong(new ParameterBag(['form_followup_interval' => ' ' . str_repeat('a', 64) . ' '])));
    }

    public function testWhileTheSettingIsOffAPostedFollowUpIsNotSaved(): void
    {
        $posted = new ParameterBag(['form_action' => 'save', 'form_pid' => '5', 'form_followup_interval' => '4 wks']);

        $this->assertSame('4 wks', FollowupInterval::posted(FollowupInterval::form($posted, true)));
        // Off: as if the form had no field, so the stored follow-up is kept; the rest stays.
        $off = FollowupInterval::form($posted, false);
        $this->assertNull(FollowupInterval::posted($off));
        $this->assertSame(5, FollowupInterval::postedPatientId($off));
        $this->assertSame('4 wks', $posted->getString('form_followup_interval'));
        // Nor is one too long refused while it is off: it isn't saved.
        $this->assertFalse(FollowupInterval::isTooLong(FollowupInterval::form(
            new ParameterBag(['form_followup_interval' => str_repeat('a', 65)]),
            false
        )));
    }

    public function testThePostedPatientIsReadAsPcPidIsWritten(): void
    {
        $this->assertSame(5, FollowupInterval::postedPatientId(new ParameterBag(['form_pid' => '05'])));
        $this->assertSame(5, FollowupInterval::postedPatientId(new ParameterBag(['form_pid' => ' 5 '])));
        $this->assertSame(0, FollowupInterval::postedPatientId(new ParameterBag(['form_pid' => ''])));
        $this->assertSame(0, FollowupInterval::postedPatientId(new ParameterBag([])));
        $this->assertSame(0, FollowupInterval::postedPatientId(new ParameterBag(['form_pid' => 'x5'])));
    }
}
