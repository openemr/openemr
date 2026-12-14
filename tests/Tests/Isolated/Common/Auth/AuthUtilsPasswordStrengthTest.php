<?php

/**
 * Verifies the public password-strength policy used by AuthUtils.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class AuthUtilsPasswordStrengthTest extends TestCase
{
    private bool $hadSecurePassword = false;
    private mixed $securePasswordBefore = null;

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $this->hadSecurePassword = $globals->has('secure_password');
        if ($this->hadSecurePassword) {
            // Preserve the original value and type for the rest of the test suite.
            $this->securePasswordBefore = $globals->all()['secure_password'];
        }
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadSecurePassword) {
            $globals->set('secure_password', $this->securePasswordBefore);
        } else {
            $globals->remove('secure_password');
        }
    }

    public function testSecurePasswordRequiresAllFourCharacterClasses(): void
    {
        OEGlobalsBag::getInstance()->set('secure_password', true);

        $this->assertTrue(AuthUtils::isPasswordStrongEnough('Abcd123!'));
        $this->assertFalse(AuthUtils::isPasswordStrongEnough('abcd123!'));
        $this->assertFalse(AuthUtils::isPasswordStrongEnough('ABCD123!'));
        $this->assertFalse(AuthUtils::isPasswordStrongEnough('Abcd!!!'));
        $this->assertFalse(AuthUtils::isPasswordStrongEnough('Abcd1234'));
    }

    public function testWeakPasswordIsAcceptedWhenStrengthPolicyIsDisabled(): void
    {
        OEGlobalsBag::getInstance()->set('secure_password', false);

        $this->assertTrue(AuthUtils::isPasswordStrongEnough('weak'));
    }
}
