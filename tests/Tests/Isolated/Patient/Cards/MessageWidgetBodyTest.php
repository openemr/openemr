<?php

/**
 * Check the patient Messages widget's handling of note headers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Cards;

use OpenEMR\Patient\Cards\MessageWidgetBody;
use PHPUnit\Framework\TestCase;

final class MessageWidgetBodyTest extends TestCase
{
    public function testMissingBodyDisplaysNoText(): void
    {
        self::assertSame('', MessageWidgetBody::withoutHeaders(null, 'staff.a'));
    }

    public function testMissingSenderPreservesAnUnverifiedHeader(): void
    {
        $body = '2026-02-08 09:15 (staff.a) Call back';
        self::assertSame($body, MessageWidgetBody::withoutHeaders($body, null));
    }

    public function testUnassignedMessageHasOnlyASender(): void
    {
        self::assertSame('Call back', MessageWidgetBody::withoutHeaders('2026-02-08 09:15 (staff.a+1) Call back', 'staff.a+1'));
    }

    public function testSenderNameCanContainPunctuation(): void
    {
        self::assertSame('Call back', MessageWidgetBody::withoutHeaders('2026-02-08 09:15 (team/a(2)) Call back', 'team/a(2)'));
    }

    public function testSenderAndDateInTheMessageBodyArePreserved(): void
    {
        $text = "Schedule:\n2026-02-09 09:00 (staff.a) Review request";
        $body = '2026-02-08 09:15 (staff.a to team-b) ' . $text;
        self::assertSame($text, MessageWidgetBody::withoutHeaders($body, 'staff.a'));
    }

    public function testThreadKeepsEachMessageOnItsOwnLine(): void
    {
        $body = "2026-02-08 09:15 (staff.a) First\r\n2026-02-08 10:00 (team-b to staff.a) Second\n2026-02-08 11:45 (staff.a to -patient-) Third";
        self::assertSame("First\r\nSecond\nThird", MessageWidgetBody::withoutHeaders($body, 'staff.a'));
    }

    public function testDatesInTheTextAndPatientChangeNoticesStayVisible(): void
    {
        $body = "Return at 2026-02-08 15:30 (office) today.\n2026-02-08 16:30 (follow up) tomorrow.\n2026-02-08 19:30 (patient set by staff.a)";
        self::assertSame($body, MessageWidgetBody::withoutHeaders($body, 'staff.a'));
    }
}
