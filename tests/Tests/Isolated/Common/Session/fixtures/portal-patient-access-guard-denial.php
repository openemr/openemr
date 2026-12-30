<?php

/**
 * Child-process fixture for PortalPatientAccessGuard denial behavior.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses -- subprocess fixture; split files would let the autoloader find these stand-ins

declare(strict_types=1);

namespace OpenEMR\BC {
    final class PortalGuardTestLogger
    {
        /** @param array<string, mixed> $context */
        public function warning(string $message, array $context = []): void
        {
        }
    }

    final class ServiceContainer
    {
        public static function getLogger(): PortalGuardTestLogger
        {
            return new PortalGuardTestLogger();
        }
    }
}

namespace OpenEMR\Common\Logging {
    final class EventAuditLogger
    {
        public static function getInstance(): self
        {
            return new self();
        }

        public function newEvent(mixed ...$arguments): void
        {
        }
    }
}

namespace {
    use OpenEMR\Common\Session\PortalPatientAccessGuard;
    use OpenEMR\Common\Session\SessionWrapperFactory;
    use OpenEMR\Core\OEGlobalsBag;
    use Symfony\Component\HttpFoundation\Session\Session;
    use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

    require_once dirname(__DIR__, 6) . '/vendor/autoload.php';

    // Keep the real xlt()/xl() response path while preventing this isolated
    // child process from attempting a translation database lookup.
    $GLOBALS['disable_translation'] = true;

    $sessionPid = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
    $requestedPid = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
    if ($sessionPid === false || $requestedPid === false) {
        fwrite(STDERR, "Expected session and requested patient IDs.\n");
        exit(2);
    }

    $session = new Session(new MockArraySessionStorage());
    $session->set('patient_portal_onsite_two', true);
    SessionWrapperFactory::getInstance()->setActiveSession($session);
    OEGlobalsBag::getInstance()->set('bootstrap_pid', $sessionPid);

    $check = $argv[3] ?? 'assertCanRead';
    match ($check) {
        'assertCanRead' => PortalPatientAccessGuard::assertCanRead($requestedPid),
        'assertCanReadDocuments' => PortalPatientAccessGuard::assertCanReadDocuments($requestedPid),
        'assertCanAddDocument' => PortalPatientAccessGuard::assertCanAddDocument($requestedPid),
        'assertCanWriteDocuments' => PortalPatientAccessGuard::assertCanWriteDocuments($requestedPid),
        default => (static function () use ($check): never {
            fwrite(STDERR, "Unknown guard check: {$check}\n");
            exit(2);
        })(),
    };
}
