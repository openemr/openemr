<?php

/**
 * Isolated tests for DatabaseOidcRefreshAuditLogger.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Audit;

use OpenEMR\Common\Auth\Oidc\Audit\DatabaseOidcRefreshAuditLogger;
use OpenEMR\Common\Logging\EventAuditLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DatabaseOidcRefreshAuditLoggerIsolatedTest extends TestCase
{
    /** @var list<array{string, string, string, int, string}> */
    private array $events = [];

    #[Test]
    public function writesEachOutcomeAsALoginEvent(): void
    {
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->method('newEvent')->willReturnCallback(
            function (string $event, string $user, string $group, int $success, string $comment): void {
                $this->events[] = [$event, $user, $group, $success, $comment];
            },
        );
        $logger = new DatabaseOidcRefreshAuditLogger($auditLogger);

        $logger->csrfFailed('doctor');
        $logger->discoveryFailed('doctor');
        $logger->tokenValidationFailed('doctor');
        $logger->identityMismatch('doctor');
        $logger->refreshRejected('doctor', 'user is not active');
        $logger->refreshSucceeded('doctor');

        self::assertSame([
            ['login', 'doctor', '', 0, 'OIDC refresh failed: CSRF verification'],
            ['login', 'doctor', '', 0, 'OIDC refresh failed: discovery error'],
            ['login', 'doctor', '', 0, 'OIDC refresh failed: token validation'],
            ['login', 'doctor', '', 0, 'OIDC refresh failed: token is for another identity'],
            ['login', 'doctor', '', 0, 'OIDC refresh denied: user is not active'],
            ['login', 'doctor', '', 1, 'OIDC session refreshed'],
        ], $this->events);
    }
}
