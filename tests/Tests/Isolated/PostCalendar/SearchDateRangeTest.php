<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Cyril Beslay <cicoub13@users.noreply.github.com>
 * @copyright Copyright (c) 2027 Cyril Beslay
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PostCalendar;

use OpenEMR\PostCalendar\SearchDateRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('postcalendar')]
final class SearchDateRangeTest extends TestCase
{
    public function testPassesBothDatesThrough(): void
    {
        self::assertSame(
            ['start' => '01/02/2027', 'end' => '01/09/2027'],
            SearchDateRange::eventArgs('01/02/2027', '01/09/2027'),
        );
    }

    /**
     * @return array<string, array{mixed, mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function incompleteRangeProvider(): array
    {
        return [
            'both blank' => ['', ''],
            'both missing' => [null, null],
            'blank start' => ['', '01/09/2027'],
            'blank end' => ['01/02/2027', ''],
            'array start' => [['01/02/2027'], '01/09/2027'],
        ];
    }

    #[DataProvider('incompleteRangeProvider')]
    public function testLeavesBothDatesOutWhenEitherIsUnusable(mixed $start, mixed $end): void
    {
        self::assertSame([], SearchDateRange::eventArgs($start, $end));
    }
}
