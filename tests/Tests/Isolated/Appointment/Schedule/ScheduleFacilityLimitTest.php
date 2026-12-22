<?php

/**
 * Isolated ScheduleFacilityLimit Test
 *
 * The calendar's facility rule for the schedule windows: a user's facilities limit the
 * providers only when "Restrict Users to Facilities" is on and the user isn't an authorized
 * provider.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Schedule;

use OpenEMR\Appointment\Schedule\ScheduleFacilityLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ScheduleFacilityLimitTest extends TestCase
{
    /**
     * @param array<string, mixed> $values
     */
    private static function session(array $values): Session
    {
        $session = new Session(new MockArraySessionStorage());
        foreach ($values as $key => $value) {
            $session->set($key, $value);
        }
        return $session;
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('limitProvider')]
    public function testLimit(array $values, bool $restrict, ?int $expected): void
    {
        self::assertSame($expected, ScheduleFacilityLimit::userId(self::session($values), $restrict));
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function limitProvider(): array
    {
        return [
            'setting off' => [['authUserID' => '42', 'userauthorized' => '0'], false, null],
            'authorized provider (string)' => [['authUserID' => '42', 'userauthorized' => '1'], true, null],
            'authorized provider (int)' => [['authUserID' => 42, 'userauthorized' => 1], true, null],
            'staff, ID as text' => [['authUserID' => '42', 'userauthorized' => '0'], true, 42],
            'staff, ID as a number' => [['authUserID' => 42, 'userauthorized' => 0], true, 42],
            'staff, no ID' => [['userauthorized' => '0'], true, 0],
            'staff, ID not a number' => [['authUserID' => 'x', 'userauthorized' => '0'], true, 0],
        ];
    }
}
