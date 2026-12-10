<?php

/**
 * CalendarSlot Isolated Test
 *
 * A slot's length: none, 0 to one day, and nothing outside that.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Reschedule;

use DateTimeImmutable;
use DomainException;
use OpenEMR\Appointment\Reschedule\CalendarSlot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarSlotTest extends TestCase
{
    public function testALengthOfNoneOrMoreIsKept(): void
    {
        $day = new DateTimeImmutable('2026-03-09');

        $this->assertNull((new CalendarSlot($day, '09:30', 7))->duration);
        $this->assertSame(0, (new CalendarSlot($day, '', 7, 0))->duration);
        $this->assertSame(CalendarSlot::LONGEST_DURATION, (new CalendarSlot($day, '23:59', 7, 2592000))->duration);
        $this->assertSame(90000, (new CalendarSlot($day, '09:30', 7, 90000))->duration);
        // Only a length that is saved is capped (by the endpoint): one that was shown is compared.
        $this->assertSame(2678400, (new CalendarSlot($day, '09:30', 7, 2678400))->duration);
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function lengthOutOfRangeProvider(): array
    {
        return [
            'negative' => [-1],
            'very negative' => [PHP_INT_MIN],
        ];
    }

    #[DataProvider('lengthOutOfRangeProvider')]
    public function testALengthOutOfRangeIsRefused(int $duration): void
    {
        $this->expectException(DomainException::class);

        new CalendarSlot(new DateTimeImmutable('2026-03-09'), '09:30', 7, $duration);
    }
}
