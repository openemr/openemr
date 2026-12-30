<?php

/**
 * MfaUtils::mustEnrollMfa() — the decision behind the force_mfa global.
 *
 * mustEnrollMfa(true) is what interface/main/main_screen.php uses to send a
 * user with no second factor to TOTP enrollment instead of their dashboard
 * when the force_mfa global is on. The three properties locked in here:
 *
 *   1. force_mfa on + no registration  -> must enroll.
 *   2. force_mfa on + any registration -> need not (they are challenged for
 *      the factor they have, TOTP or U2F, instead).
 *   3. force_mfa off                    -> never, whatever the user has.
 *
 * DB-backed because MfaUtils loads the user's registrations from
 * login_mfa_registrations in its constructor. Each test uses a users row of
 * its own, so a run that stops early never touches a real user's factors.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Auth\MfaUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

class MfaUtilsMustEnrollTest extends TestCase
{
    private int $userId = 0;
    private bool $originalHttpHostWasSet = false;
    private ?string $originalHttpHost = null;

    protected function setUp(): void
    {
        parent::setUp();
        // MfaUtils reads $_SERVER['HTTP_HOST'] in its constructor, which is
        // unset under the CLI test runner. Give it a value and restore it.
        $this->originalHttpHostWasSet = array_key_exists('HTTP_HOST', $_SERVER);
        $this->originalHttpHost = is_string($_SERVER['HTTP_HOST'] ?? null) ? $_SERVER['HTTP_HOST'] : null;
        if (!isset($_SERVER['HTTP_HOST']) || !is_string($_SERVER['HTTP_HOST']) || $_SERVER['HTTP_HOST'] === '') {
            $_SERVER['HTTP_HOST'] = 'localhost';
        }

        $uuid = Uuid::uuid4()->toString();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `users` (`uuid`, `username`, `fname`, `lname`, `active`, `authorized`) "
                . "VALUES (?, ?, 'MfaUtilsMustEnrollTest', 'Fixture', 1, 0)",
            [UuidRegistry::uuidToBytes($uuid), 'mfa-enroll-fixture-' . $uuid]
        );
        $row = QueryUtils::querySingleRow(
            "SELECT `id` FROM `users` WHERE `uuid` = ?",
            [UuidRegistry::uuidToBytes($uuid)]
        );
        $id = is_array($row) && is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        if ($id === 0) {
            $this->fail('test user was not inserted');
        }
        $this->userId = $id;
    }

    protected function tearDown(): void
    {
        if ($this->userId !== 0) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM login_mfa_registrations WHERE user_id = ?",
                [$this->userId]
            );
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM `users` WHERE `id` = ?",
                [$this->userId],
                noLog: true
            );
        }
        if ($this->originalHttpHostWasSet) {
            $_SERVER['HTTP_HOST'] = $this->originalHttpHost;
        } else {
            unset($_SERVER['HTTP_HOST']);
        }
        parent::tearDown();
    }

    #[Test]
    public function unenrolledUserMustEnrollOnlyWhenForced(): void
    {
        $mfa = new MfaUtils($this->userId);
        $this->assertFalse($mfa->isMfaRequired(), 'test setup: the user should have no factor');
        $this->assertTrue($mfa->mustEnrollMfa(true), 'force on + no factor must send the user to enrollment');
        $this->assertFalse($mfa->mustEnrollMfa(false), 'force off never forces enrollment');
    }

    #[Test]
    public function totpEnrolledUserNeedNotEnroll(): void
    {
        $this->insertRegistration('TOTP', 'test-totp', 'encrypted-secret-placeholder');
        $mfa = new MfaUtils($this->userId);
        $this->assertTrue($mfa->isMfaRequired(), 'test setup: the user should be enrolled');
        $this->assertFalse($mfa->mustEnrollMfa(true), 'a user with TOTP is challenged, not re-enrolled');
        $this->assertFalse($mfa->mustEnrollMfa(false));
    }

    #[Test]
    public function u2fEnrolledUserNeedNotEnroll(): void
    {
        // A non-TOTP factor still counts as enrolled, so force_mfa leaves them alone.
        $this->insertRegistration('U2F', 'test-u2f', '{"keyHandle":"test-key-handle"}');
        $mfa = new MfaUtils($this->userId);
        $this->assertTrue($mfa->isMfaRequired(), 'test setup: U2F counts as enrolled');
        $this->assertFalse($mfa->mustEnrollMfa(true), 'force on + U2F need not enroll a second factor');
    }

    private function insertRegistration(string $method, string $name, string $var1): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO login_mfa_registrations (user_id, name, method, var1, var2, last_challenge, last_used_step) "
                . "VALUES (?, ?, ?, ?, '', NULL, NULL)",
            [$this->userId, $name, $method, $var1]
        );
    }
}
