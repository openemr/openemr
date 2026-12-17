<?php

/**
 * Isolated RepeatStyle Test
 *
 * Reading how an appointment repeats from its stored pc_recurrtype.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment;

use OpenEMR\Appointment\RepeatStyle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RepeatStyleTest extends TestCase
{
    #[DataProvider('recurrTypes')]
    public function testReadsTheRepeatStyle(mixed $recurrType, RepeatStyle $expected): void
    {
        $this->assertSame($expected, RepeatStyle::fromRecurrType($recurrType));
    }

    /**
     * @return array<string, array{mixed, RepeatStyle}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function recurrTypes(): array
    {
        return [
            'a new appointment' => [0, RepeatStyle::None],
            'stored as not repeating' => ['0', RepeatStyle::None],
            'every nth day, week, month or year' => ['1', RepeatStyle::Regular],
            'an nth weekday of the month' => [2, RepeatStyle::Regular],
            'days of every week' => ['3', RepeatStyle::DaysOfWeek],
            'an unknown type' => ['4', RepeatStyle::None],
            'not a number' => ['week', RepeatStyle::None],
            'a negative number' => ['-1', RepeatStyle::None],
            'missing' => [null, RepeatStyle::None],
        ];
    }
}
