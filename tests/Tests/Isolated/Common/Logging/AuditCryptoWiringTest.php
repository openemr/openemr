<?php

/**
 * How the audit logger encrypts and categorizes a comment that names a social security number.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use Doctrine\DBAL\Connection;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\AuditQueryDetail;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\EventCategory;
use OpenEMR\Core\OEGlobalsBag;
use ParagonIE\ConstantTime\Base64;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class AuditCryptoWiringTest extends TestCase
{
    private const string SQL = 'UPDATE patient_data SET ss = ? WHERE pid = ?';

    private string $recorded = '';

    private string $category = '';

    protected function setUp(): void
    {
        ServiceContainer::reset();
        $legacy = $this->createMock(CryptoInterface::class);
        $legacy->expects($this->never())->method('encryptForDatabase');
        ServiceContainer::override(CryptoInterface::class, $legacy);
    }

    protected function tearDown(): void
    {
        ServiceContainer::reset();
    }

    public function testLoggerWithoutAuditConnectionRedacts(): void
    {
        $logger = new EventAuditLogger(
            sink: $this->sink(),
            session: $this->session(),
            config: $this->config(),
            breakglassChecker: $this->createStub(BreakglassCheckerInterface::class),
            clock: $this->clock(),
        );
        $logger->auditSQLEvent(self::SQL, true, ['123-45-6789', 4]);

        self::assertSame(self::SQL . " ('[redacted]','4')", $this->recorded);
    }

    public function testCategoryComesFromTheValuesBeforeRedaction(): void
    {
        $logger = new EventAuditLogger(
            sink: $this->sink(),
            session: $this->session(),
            config: $this->config(true),
            breakglassChecker: $this->createStub(BreakglassCheckerInterface::class),
            clock: $this->clock(),
        );
        $logger->auditSQLEvent(
            'SELECT lists.id FROM lists JOIN patient_data ON lists.pid = patient_data.pid WHERE lists.type = ? AND patient_data.ss = ?',
            true,
            ['medical_problem', '123-45-6789']
        );

        self::assertSame('Problem List', $this->category);
        self::assertStringNotContainsString('medical_problem', $this->recorded);
        self::assertStringNotContainsString('123-45-6789', $this->recorded);
    }

    public function testContainerLoggerGetsItsOwnAuditConnection(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $hadSetting = $bag->has('enable_auditlog');
        $previousSetting = $bag->getBoolean('enable_auditlog');
        // A set value keeps the logger from reading site globals, so no
        // connection is opened while it is built.
        $bag->set('enable_auditlog', false);
        $instances = new \ReflectionProperty(EventAuditLogger::class, 'instances');
        $savedInstances = $instances->getValue();
        $instances->setValue(null, []);
        try {
            $defs = require dirname(__DIR__, 5) . '/config/audit.php';
            self::assertIsArray($defs);
            $build = $defs[EventAuditLogger::class] ?? null;
            self::assertInstanceOf(\Closure::class, $build);

            $logger = $build();
            self::assertInstanceOf(EventAuditLogger::class, $logger);
            self::assertInstanceOf(Connection::class, (new \ReflectionProperty(EventAuditLogger::class, 'auditConn'))->getValue($logger));
        } finally {
            $instances->setValue(null, $savedInstances);
            if ($hadSetting) {
                $bag->set('enable_auditlog', $previousSetting);
            } else {
                $bag->remove('enable_auditlog');
            }
        }
    }

    private function sink(): SinkInterface
    {
        $sink = $this->createStub(SinkInterface::class);
        $sink->method('record')->willReturnCallback(function (Event $event): void {
            $this->recorded = Base64::decode($event->comments);
            $this->category = $event->category ?? '';
        });
        return $sink;
    }

    private function session(): SessionInterface
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUser', 'testuser');
        $session->set('authProvider', 'default');
        return $session;
    }

    private function config(bool $queries = false): AuditConfig
    {
        return new AuditConfig(
            enabled: true,
            forceBreakglass: false,
            queryEvents: $queries,
            httpRequestEvents: false,
            enabledEventTypes: [EventCategory::PatientRecord],
            // One row per statement, so the category is recorded right away.
            queryDetail: AuditQueryDetail::Statement,
        );
    }

    private function clock(): ClockInterface
    {
        return new FrozenClock(new \DateTimeImmutable('2026-01-15 10:30:00'));
    }
}
