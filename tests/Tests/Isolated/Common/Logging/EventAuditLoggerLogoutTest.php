<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class EventAuditLoggerLogoutTest extends TestCase
{
    #[Test]
    public function logsASignOut(): void
    {
        $event = $this->logLogout('admin', 'Default', timedOut: false);

        self::assertInstanceOf(Event::class, $event);
        self::assertSame('logout', $event->event);
        self::assertSame('admin', $event->user);
        self::assertSame('Default', $event->group);
        self::assertSame(1, $event->success);
        self::assertSame(base64_encode('success'), $event->comments);
    }

    #[Test]
    public function logsATimedOutSignOutAsAFailure(): void
    {
        $event = $this->logLogout('admin', 'Default', timedOut: true);

        self::assertInstanceOf(Event::class, $event);
        self::assertSame(0, $event->success);
        self::assertSame(base64_encode('timeout, so force logout'), $event->comments);
    }

    #[Test]
    #[DataProvider('sessionsNamingNobody')]
    public function logsNothingForASessionThatNamesNobody(?string $user, ?string $group): void
    {
        self::assertNull($this->logLogout($user, $group, timedOut: false));
    }

    /**
     * @return array<string, array{?string, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sessionsNamingNobody(): array
    {
        return [
            'no user' => [null, 'Default'],
            'empty user' => ['', 'Default'],
            'no group' => ['admin', null],
            'empty group' => ['admin', ''],
        ];
    }

    private function logLogout(?string $user, ?string $group, bool $timedOut): ?Event
    {
        $session = new Session(new MockArraySessionStorage());
        if ($user !== null) {
            $session->set('authUser', $user);
        }
        if ($group !== null) {
            $session->set('authProvider', $group);
        }
        $recorded = null;
        $sink = $this->createMock(SinkInterface::class);
        $sink->method('record')->willReturnCallback(static function (Event $event) use (&$recorded): void {
            $recorded = $event;
        });
        $logger = new EventAuditLogger(
            sink: $sink,
            session: $session,
            config: new AuditConfig(enabled: true, forceBreakglass: false, queryEvents: true, httpRequestEvents: true, enabledEventTypes: []),
            breakglassChecker: $this->createMock(BreakglassCheckerInterface::class),
            clock: new FrozenClock(new \DateTimeImmutable('2026-01-15 10:30:00')),
        );

        $logger->logLogout($session, $timedOut);
        return $recorded;
    }
}
