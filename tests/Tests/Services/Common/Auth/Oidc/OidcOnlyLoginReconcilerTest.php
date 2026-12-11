<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\Oidc;

use OpenEMR\Common\Auth\Oidc\Event\OidcProviderReadinessEvent;
use OpenEMR\Common\Auth\Oidc\OidcOnlyLogin;
use OpenEMR\Common\Auth\Oidc\OidcOnlyLoginReconciler;
use OpenEMR\Common\Auth\Oidc\OidcProviderReadiness;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class OidcOnlyLoginReconcilerTest extends TestCase
{
    private const FLAGS = [OidcOnlyLogin::LOCAL_LOGIN_DISABLED, OidcOnlyLogin::OIDC_ENABLED];

    /** @var array<string, ?string> */
    private array $savedFlags = [];
    private EventDispatcher $dispatcher;
    private EventAuditLogger&MockObject $auditLogger;
    private Session $session;

    protected function setUp(): void
    {
        foreach (self::FLAGS as $name) {
            $value = QueryUtils::fetchSingleValue('SELECT `gl_value` FROM `globals` WHERE `gl_name` = ? AND `gl_index` = 0', 'gl_value', [$name]);
            $this->savedFlags[$name] = is_string($value) ? $value : null;
        }
        $this->dispatcher = new EventDispatcher();
        $this->auditLogger = $this->createMock(EventAuditLogger::class);
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->set('authUser', 'admin');
        $this->session->set('authProvider', 'Default');
    }

    protected function tearDown(): void
    {
        foreach ($this->savedFlags as $name => $value) {
            $this->setFlag($name, $value);
        }
    }

    public function testTurnsOidcOnlyLoginOffWhenTheProviderIsNotReady(): void
    {
        $this->setFlag(OidcOnlyLogin::LOCAL_LOGIN_DISABLED, '1');
        $this->setFlag(OidcOnlyLogin::OIDC_ENABLED, '1');
        $this->dispatcher->addListener(OidcProviderReadinessEvent::EVENT_NAME, static function (): void {
        });
        $this->auditLogger->expects(self::once())->method('newEvent')->with(
            'security-administration-update',
            'admin',
            'Default',
            1,
            self::stringContains('OIDC-only login turned off'),
        );

        self::assertTrue($this->reconciler()->reconcile($this->session));
        self::assertSame('0', $this->flag(OidcOnlyLogin::LOCAL_LOGIN_DISABLED));
    }

    public function testKeepsOidcOnlyLoginWhenNoProviderModuleAnswers(): void
    {
        $this->setFlag(OidcOnlyLogin::LOCAL_LOGIN_DISABLED, '1');
        $this->setFlag(OidcOnlyLogin::OIDC_ENABLED, '1');
        $this->auditLogger->expects(self::never())->method('newEvent');

        self::assertFalse($this->reconciler()->reconcile($this->session));
        self::assertSame('1', $this->flag(OidcOnlyLogin::LOCAL_LOGIN_DISABLED));
    }

    public function testDoesNothingWhileOidcOnlyLoginIsOff(): void
    {
        $this->setFlag(OidcOnlyLogin::LOCAL_LOGIN_DISABLED, '0');
        $this->dispatcher->addListener(OidcProviderReadinessEvent::EVENT_NAME, static function (): never {
            throw new \LogicException('readiness must not be asked');
        });
        $this->auditLogger->expects(self::never())->method('newEvent');

        self::assertFalse($this->reconciler()->reconcile($this->session));
    }

    private function reconciler(): OidcOnlyLoginReconciler
    {
        return new OidcOnlyLoginReconciler(new OidcProviderReadiness($this->dispatcher, new NullLogger()), $this->auditLogger);
    }

    private function flag(string $name): ?string
    {
        $value = QueryUtils::fetchSingleValue('SELECT `gl_value` FROM `globals` WHERE `gl_name` = ? AND `gl_index` = 0', 'gl_value', [$name]);
        return is_string($value) ? $value : null;
    }

    private function setFlag(string $name, ?string $value): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `globals` WHERE `gl_name` = ?', [$name]);
        if ($value !== null) {
            QueryUtils::sqlStatementThrowException('INSERT INTO `globals` (`gl_name`, `gl_index`, `gl_value`) VALUES (?, 0, ?)', [$name, $value]);
        }
    }
}
