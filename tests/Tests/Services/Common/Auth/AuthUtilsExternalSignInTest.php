<?php

/**
 * AuthUtils' external sign-in checks against a real database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\MfaEnrollmentGate;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionHelper;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use OpenEMR\Common\Auth\PendingMfaLogin;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use ParagonIE\ConstantTime\Base64;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class AuthUtilsExternalSignInTest extends TestCase
{
    private const ISSUER = 'https://auth-utils-oidc-test.example';
    private const TEST_USERNAME = 'auth-utils-oidc-test';
    private const TEST_IP = '192.0.2.77';
    private const MISSING_USER_ID = 990004;

    private SessionInterface $previousSession;
    private Session $session;
    private mixed $previousRemoteAddr;
    private int $lastLogId = 0;
    /** @var array<string, mixed> */
    private array $previousGlobals = [];

    protected function setUp(): void
    {
        $factory = SessionWrapperFactory::getInstance();
        $this->previousSession = $factory->getActiveSession();
        $this->session = new Session(new MockArraySessionStorage());
        $factory->setActiveSession($this->session);
        $this->previousRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = self::TEST_IP;
        $lastLogId = QueryUtils::fetchSingleValue('SELECT MAX(`id`) AS `id` FROM `log`', 'id');
        $this->lastLogId = is_numeric($lastLogId) ? (int) $lastLogId : 0;
        $this->deleteTestRows();
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows();
        $globals = OEGlobalsBag::getInstance();
        foreach ($this->previousGlobals as $key => $value) {
            $globals->set($key, $value);
        }
        $_SERVER['REMOTE_ADDR'] = $this->previousRemoteAddr;
        SessionWrapperFactory::getInstance()->setActiveSession($this->previousSession);
    }

    public function testStartOidcSessionSignsInTheLinkedUser(): void
    {
        $adminId = self::adminId();

        self::assertTrue((new AuthUtils('login'))->startOidcSession(new ExternalIdentityMapping($adminId, self::ISSUER, 'admin-subject')));

        self::assertSame('admin', $this->session->get('authUser'));
        self::assertSame($adminId, ValidationUtils::parsePositiveInt($this->session->get('authUserID')));
        self::assertSame('Default', $this->session->get('authProvider'));
        self::assertTrue(MfaEnrollmentGate::isUndecided($this->session));
        $this->setTokenMetadata();
        self::assertTrue(AuthUtils::authCheckSession());
        self::assertSame(1, $this->auditRows('Auth success via OIDC by user ID ' . $adminId . ' *'));
    }

    /**
     * Earlier releases ignore the token, and compare authPass with the stored
     * hash itself. That comparison has to fail, so they end the session.
     */
    public function testEarlierReleasesDoNotAcceptAnOidcSession(): void
    {
        self::assertTrue((new AuthUtils('login'))->startOidcSession(new ExternalIdentityMapping(self::adminId(), self::ISSUER, 'admin-subject')));
        $this->setTokenMetadata();

        self::assertNotSame(self::storedHash('admin'), $this->session->get('authPass'));
        self::assertTrue(AuthUtils::authCheckSession());
    }

    public function testAnOidcSessionThatLosesItsTokenIsRefused(): void
    {
        self::assertTrue((new AuthUtils('login'))->startOidcSession(new ExternalIdentityMapping(self::adminId(), self::ISSUER, 'admin-subject')));
        $this->setTokenMetadata();

        (new OidcSessionHelper($this->session))->clearTokenMetadata();

        self::assertFalse(AuthUtils::authCheckSession());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testChangingYourOwnPasswordKeepsTheSession(bool $oidc): void
    {
        $userId = self::insertUser(active: true);
        QueryUtils::sqlStatementThrowException('UPDATE `users` SET `uuid` = ? WHERE `id` = ?', [UuidRegistry::uuidToBytes(Uuid::uuid4()->toString()), $userId], true);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `users_secure` (`id`, `username`, `password`) VALUES (?, ?, ?)',
            [$userId, self::TEST_USERNAME, password_hash('Current-Password-1!', PASSWORD_BCRYPT)],
            true,
        );
        AuthUtils::setUserSessionVariables(self::TEST_USERNAME, 'replaced below', ['id' => $userId, 'authorized' => 0, 'see_auth' => 1], 'Default');
        if ($oidc) {
            $this->setTokenMetadata();
        }
        $currentPassword = 'Current-Password-1!';
        $newPassword = 'Changed-Password-2!';

        self::assertTrue((new AuthUtils())->updatePassword($userId, $userId, $currentPassword, $newPassword));

        self::assertTrue(AuthUtils::authCheckSession());
        self::assertSame(!$oidc, self::storedHash(self::TEST_USERNAME) === $this->session->get('authPass'));
    }

    /** A failure right after the password check, before auth.inc.php records the sign-in, must not leave it finished. */
    public function testAPasswordLoginIsUndecidedAsSoonAsItNamesTheUser(): void
    {
        $password = 'pass';

        self::assertTrue((new AuthUtils('login'))->confirmPassword('admin', $password));

        self::assertSame('admin', $this->session->get('authUser'));
        self::assertTrue(MfaEnrollmentGate::isUndecided($this->session));
    }

    public function testStartOidcSessionRefusesAMissingUser(): void
    {
        self::assertFalse((new AuthUtils('login'))->startOidcSession(new ExternalIdentityMapping(self::MISSING_USER_ID, self::ISSUER, 'missing')));

        self::assertNull($this->session->get('authUser'));
        self::assertSame(1, $this->auditRows('OIDC failure: ' . self::TEST_IP . ' user ID ' . self::MISSING_USER_ID . ' * not in user table'));
    }

    public function testStartOidcSessionRefusesAnInactiveUser(): void
    {
        $userId = self::insertUser(active: true);
        QueryUtils::sqlStatementThrowException('UPDATE `users` SET `active` = 0 WHERE `id` = ?', [$userId]);

        self::assertFalse((new AuthUtils('login'))->startOidcSession(new ExternalIdentityMapping($userId, self::ISSUER, 'inactive')));

        self::assertNull($this->session->get('authUser'));
        self::assertSame(1, $this->auditRows('OIDC failure: ' . self::TEST_IP . ' user ID ' . $userId . ' * is not active'));
    }

    public function testCheckExternalAccountNamesEachFailure(): void
    {
        self::assertSame('not in user table', AuthUtils::checkExternalAccount([])->failure);
        self::assertSame('is not active', AuthUtils::checkExternalAccount(['username' => self::TEST_USERNAME, 'active' => '0'])->failure);
        self::assertSame('does not belong to a group', AuthUtils::checkExternalAccount(['username' => self::TEST_USERNAME, 'active' => '1'])->failure);

        QueryUtils::sqlStatementThrowException('INSERT INTO `groups` (`name`, `user`) VALUES (?, ?)', ['Default', self::TEST_USERNAME], true);
        $status = AuthUtils::checkExternalAccount(['username' => self::TEST_USERNAME, 'active' => 1]);
        self::assertSame('is not in any phpGACL groups', $status->failure);
        self::assertSame('Default', $status->authGroup);

        QueryUtils::sqlStatementThrowException('UPDATE `groups` SET `name` = ? WHERE `user` = ?', ['0', self::TEST_USERNAME], true);
        self::assertSame('does not belong to a group', AuthUtils::checkExternalAccount(['username' => self::TEST_USERNAME, 'active' => 1])->failure);
    }

    public function testCheckExternalAccountAllowsTheAdministrator(): void
    {
        $status = AuthUtils::checkExternalAccount(['username' => 'admin', 'active' => '1']);

        self::assertNull($status->failure);
        self::assertSame('admin', $status->username);
        self::assertSame('Default', $status->authGroup);
        self::assertNotSame('', $status->passwordHash);
    }

    public function testIsExternalLoginAllowedRefusesABlockedAddress(): void
    {
        $this->setGlobal('ip_max_failed_logins', 3);
        $authUtils = new AuthUtils('login');
        self::assertTrue($authUtils->isExternalLoginAllowed('OIDC failure'));

        QueryUtils::sqlStatementThrowException(
            'UPDATE `ip_tracking` SET `ip_force_block` = 1, `ip_no_prevent_timing_attack` = 1 WHERE `ip_string` = ?',
            [self::TEST_IP],
        );

        self::assertFalse($authUtils->isExternalLoginAllowed('OIDC failure'));
        self::assertSame(1, $this->auditRows('OIDC failure: ' . self::TEST_IP . '. IP address has been manually blocked'));
    }

    public function testARefusalFromABlockedAddressDoesNotExtendTheBlock(): void
    {
        $this->setGlobal('ip_max_failed_logins', 2);
        $this->setGlobal('ip_time_reset_password_max_failed_logins', 0);
        $authUtils = new AuthUtils('login');
        self::assertTrue($authUtils->isExternalLoginAllowed('OIDC failure'));
        QueryUtils::sqlStatementThrowException(
            'UPDATE `ip_tracking` SET `ip_login_fail_counter` = 2, `ip_auto_block_emailed` = 1 WHERE `ip_string` = ?',
            [self::TEST_IP],
        );

        self::assertFalse($authUtils->isExternalLoginAllowed('OIDC failure'));

        self::assertSame(2, $this->failCount());
        self::assertSame(1, $this->auditRows('OIDC failure: ' . self::TEST_IP . '. IP address exceeded maximum number of failed logins'));
    }

    #[TestWith([FirstFactor::Oidc, 2])]
    #[TestWith([FirstFactor::Password, 3])]
    public function testRefusingAHeldOidcLoginDoesNotExtendTheBlock(FirstFactor $firstFactor, int $expectedCount): void
    {
        $this->setGlobal('ip_max_failed_logins', 2);
        $this->setGlobal('ip_time_reset_password_max_failed_logins', 0);
        $authUtils = new AuthUtils('login');
        self::assertTrue($authUtils->startOidcSession(new ExternalIdentityMapping(self::adminId(), self::ISSUER, 'admin-subject')));
        $held = PendingMfaLogin::hold($this->session, '', $firstFactor, new FrozenClock(new \DateTimeImmutable('@1000')));
        $authUtils->isExternalLoginAllowed('OIDC failure');
        QueryUtils::sqlStatementThrowException(
            'UPDATE `ip_tracking` SET `ip_login_fail_counter` = 2, `ip_auto_block_emailed` = 1 WHERE `ip_string` = ?',
            [self::TEST_IP],
        );

        self::assertFalse($authUtils->mayResumeHeldLogin($held));

        self::assertSame($expectedCount, $this->failCount());
        self::assertSame(1, $this->auditRows('failure: ' . self::TEST_IP . '. IP address exceeded maximum number of failed logins'));
    }

    public function testStartOidcSessionClearsTheFailedLoginCountOnlyWhenAllowed(): void
    {
        $identity = new ExternalIdentityMapping(self::adminId(), self::ISSUER, 'admin-subject');
        $authUtils = new AuthUtils('login');
        $authUtils->isExternalLoginAllowed('OIDC failure');
        QueryUtils::sqlStatementThrowException('UPDATE `ip_tracking` SET `ip_login_fail_counter` = 2 WHERE `ip_string` = ?', [self::TEST_IP]);

        $this->setGlobal('clear_ip_counter_on_auth_success', false);
        self::assertTrue($authUtils->startOidcSession($identity));
        self::assertSame(2, $this->failCount());

        $this->setGlobal('clear_ip_counter_on_auth_success', true);
        self::assertTrue($authUtils->startOidcSession($identity));
        self::assertSame(0, $this->failCount());
    }

    public function testAHeldLoginResumesOnlyWhileItsTokenStands(): void
    {
        $authUtils = new AuthUtils('login');
        self::assertTrue($authUtils->startOidcSession(new ExternalIdentityMapping(self::adminId(), self::ISSUER, 'admin-subject')));
        $held = PendingMfaLogin::hold($this->session, '', FirstFactor::Oidc, new FrozenClock(new \DateTimeImmutable('@1000')));

        self::assertTrue($authUtils->mayResumeHeldLogin($held));
        self::assertFalse($authUtils->mayResumeHeldLogin($held, 'OIDC token expired'));
        self::assertSame(1, $this->auditRows('failure: ' . self::TEST_IP . '. OIDC token expired'));
    }

    private function setTokenMetadata(): void
    {
        $token = new ValidatedToken(new NormalizedIdentity('admin-subject', self::ISSUER), [], new \DateTimeImmutable('@2000'), null, 'key');
        (new OidcSessionHelper($this->session))->setTokenMetadata($token, 'client');
    }

    private static function storedHash(string $username): string
    {
        $hash = QueryUtils::fetchSingleValue('SELECT `password` FROM `users_secure` WHERE `username` = ?', 'password', [$username]);
        self::assertIsString($hash);
        return $hash;
    }

    private function setGlobal(string $key, mixed $value): void
    {
        $globals = OEGlobalsBag::getInstance();
        if (!array_key_exists($key, $this->previousGlobals)) {
            $this->previousGlobals[$key] = $globals->get($key);
        }
        $globals->set($key, $value);
    }

    private function failCount(): int
    {
        $count = QueryUtils::fetchSingleValue('SELECT `ip_login_fail_counter` FROM `ip_tracking` WHERE `ip_string` = ?', 'ip_login_fail_counter', [self::TEST_IP]);
        self::assertTrue(is_numeric($count));
        return (int) $count;
    }

    /**
     * Login audit rows this test wrote whose comment matches $pattern, a
     * shell wildcard. The log stores comments base64 encoded.
     */
    private function auditRows(string $pattern): int
    {
        $comments = QueryUtils::fetchTableColumn(
            'SELECT `comments` FROM `log` WHERE `event` = ? AND `id` > ?',
            'comments',
            ['login', $this->lastLogId],
        );
        $matches = array_filter(
            $comments,
            static fn (mixed $comment): bool => is_string($comment) && fnmatch($pattern, Base64::decode($comment)),
        );
        return count($matches);
    }

    private static function adminId(): int
    {
        $id = ValidationUtils::parsePositiveInt(QueryUtils::fetchSingleValue('SELECT `id` FROM `users` WHERE `username` = ?', 'id', ['admin']));
        self::assertNotNull($id);
        return $id;
    }

    private static function insertUser(bool $active): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO `users` (`username`, `active`, `authorized`) VALUES (?, ?, 0)',
            [self::TEST_USERNAME, $active ? 1 : 0],
        );
    }

    private function deleteTestRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `groups` WHERE `user` = ?', [self::TEST_USERNAME]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `users_secure` WHERE `username` = ?', [self::TEST_USERNAME]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `users` WHERE `username` = ?', [self::TEST_USERNAME]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `ip_tracking` WHERE `ip_string` = ?', [self::TEST_IP]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `log_comment_encrypt` WHERE `log_id` > ?', [$this->lastLogId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `log` WHERE `id` > ?', [$this->lastLogId]);
    }
}
