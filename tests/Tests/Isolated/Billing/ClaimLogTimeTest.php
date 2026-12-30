<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use DateTimeImmutable;
use OpenEMR\Billing\ClaimLogTime;
use PHPUnit\Framework\TestCase;

final class ClaimLogTimeTest extends TestCase
{
    private string $timeZone;

    protected function setUp(): void
    {
        $this->timeZone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timeZone);
    }

    public function testShowsMillisecondsInTheSiteTimeZone(): void
    {
        date_default_timezone_set('America/New_York');

        $this->assertSame(
            '2026-12-29 22:14:07.082',
            ClaimLogTime::format(new DateTimeImmutable('2026-12-30T03:14:07.082900+00:00'))
        );
    }
}
