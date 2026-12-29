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
use Firehed\Container\TypedContainerInterface;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\ConnectionManager;
use OpenEMR\Common\Database\ConnectionType;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\EventCategory;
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

    public function testContainerLoggerGetsTheNonAuditedConnection(): void
    {
        $connection = $this->createStub(Connection::class);
        $manager = new ConnectionManager();
        $manager->register(ConnectionType::NonAudited, static fn (): Connection => $connection);
        $services = [
            SinkInterface::class => $this->createStub(SinkInterface::class),
            SessionInterface::class => $this->session(),
            AuditConfig::class => $this->config(),
            BreakglassCheckerInterface::class => $this->createStub(BreakglassCheckerInterface::class),
            ClockInterface::class => $this->clock(),
            ConnectionManager::class => $manager,
        ];
        $container = $this->createStub(TypedContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);
        $defs = require dirname(__DIR__, 5) . '/config/audit.php';
        self::assertIsArray($defs);
        $build = $defs[EventAuditLogger::class] ?? null;
        self::assertInstanceOf(\Closure::class, $build);

        $logger = $build($container);
        self::assertInstanceOf(EventAuditLogger::class, $logger);
        self::assertSame($connection, (new \ReflectionProperty(EventAuditLogger::class, 'auditConn'))->getValue($logger));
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
        );
    }

    private function clock(): ClockInterface
    {
        return new FrozenClock(new \DateTimeImmutable('2026-01-15 10:30:00'));
    }
}
