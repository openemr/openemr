<?php

/**
 * LoginPasswordStatus: password expiry and an administrator-required change.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use DateTimeImmutable;
use OpenEMR\Common\Auth\LoginPasswordStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class LoginPasswordStatusTest extends TestCase
{
    private const NOW = '2026-12-20 15:30:00';

    public function testNoneRequiresNothing(): void
    {
        $status = LoginPasswordStatus::none();
        $this->assertFalse($status->expired);
        $this->assertFalse($status->mustChange);
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('mustChangeProvider')]
    public function testMustChangeFollowsTheFlag(array $row, bool $expected): void
    {
        $status = LoginPasswordStatus::fromRow($row, 0, new DateTimeImmutable(self::NOW), new NullLogger());
        $this->assertSame($expected, $status->mustChange);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function mustChangeProvider(): array
    {
        return [
            'set, as the driver returns it' => [['force_new_password' => '1'], true],
            'set, as an int' => [['force_new_password' => 1], true],
            'clear' => [['force_new_password' => '0'], false],
            'missing column' => [[], false],
            'null' => [['force_new_password' => null], false],
            'not a number' => [['force_new_password' => 'yes'], false],
        ];
    }

    #[DataProvider('expiryProvider')]
    public function testExpiryComparesCalendarDays(string $lastUpdate, int $days, bool $expected): void
    {
        $status = LoginPasswordStatus::fromRow(
            ['last_update_password' => $lastUpdate],
            $days,
            new DateTimeImmutable(self::NOW),
            new NullLogger()
        );
        $this->assertSame($expected, $status->expired);
    }

    /**
     * @return array<string, array{string, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function expiryProvider(): array
    {
        return [
            'expires today, early in the day' => ['2026-11-20 23:59:59', 30, true],
            'expires tomorrow' => ['2026-11-21 00:00:00', 30, false],
            'long past' => ['2025-01-01 08:00:00', 30, true],
            'expiry turned off' => ['2025-01-01 08:00:00', 0, false],
            'a negative setting turns expiry off' => ['2025-01-01 08:00:00', -5, false],
        ];
    }

    public function testAMissingChangeDateIsLoggedAndNotExpired(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('last_update_password is missing'));
        $status = LoginPasswordStatus::fromRow(['force_new_password' => '1'], 30, new DateTimeImmutable(self::NOW), $logger);
        $this->assertFalse($status->expired);
        $this->assertTrue($status->mustChange);
    }

    public function testAnUnreadableChangeDateIsLoggedAndNotExpired(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('last_update_password is not a date'));
        $status = LoginPasswordStatus::fromRow(['last_update_password' => 'not a date'], 30, new DateTimeImmutable(self::NOW), $logger);
        $this->assertFalse($status->expired);
    }
}
