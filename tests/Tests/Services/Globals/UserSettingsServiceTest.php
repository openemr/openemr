<?php

/**
 * Database tests for UserSettingsService, the replacement for library/user.inc.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Globals;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Globals\UserSettingsService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UserSettingsServiceTest extends TestCase
{
    private const USER = 987654321;
    private const OTHER_USER = 987654322;

    private string $prefix;
    private mixed $previousAuthUserId;
    private bool $previousExpandForm;

    protected function setUp(): void
    {
        $this->prefix = 'uss_test_' . bin2hex(random_bytes(6)) . '_';

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->previousAuthUserId = $session->get('authUserID');
        $session->set('authUserID', self::USER);

        $this->previousExpandForm = OEGlobalsBag::getInstance()->getBoolean('expand_form');
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `user_settings` WHERE `setting_label` LIKE ?',
            [$this->prefix . '%']
        );
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUserID', $this->previousAuthUserId);
        OEGlobalsBag::getInstance()->set('expand_form', $this->previousExpandForm);
    }

    #[Test]
    public function aMissingSettingIsNull(): void
    {
        $this->assertNull(UserSettingsService::getUserSetting($this->prefix . 'missing', self::USER));
        $this->assertFalse(UserSettingsService::checkUserSetting($this->prefix . 'missing', '1', self::USER));
    }

    #[Test]
    public function settingAValueAlsoCreatesTheGlobalDefault(): void
    {
        $label = $this->prefix . 'first';
        UserSettingsService::setUserSetting($label, 'a', self::USER);

        $this->assertSame('a', UserSettingsService::getUserSetting($label, self::USER));
        $this->assertSame('a', $this->storedValue($label, 0));
        // Another user falls back to the global default.
        $this->assertSame('a', UserSettingsService::getUserSetting($label, self::OTHER_USER));
        $this->assertTrue(UserSettingsService::checkUserSetting($label, 'a', self::OTHER_USER));
    }

    #[Test]
    public function overwritingAUserValueKeepsTheExistingDefault(): void
    {
        $label = $this->prefix . 'overwrite';
        UserSettingsService::setUserSetting($label, 'a', self::USER);
        UserSettingsService::setUserSetting($label, 'b', self::USER);

        $this->assertSame('b', $this->storedValue($label, self::USER));
        $this->assertSame('a', $this->storedValue($label, 0));
    }

    #[Test]
    public function overwriteFalseLeavesTheValueAlone(): void
    {
        $label = $this->prefix . 'keep';
        UserSettingsService::setUserSetting($label, 'a', self::USER, false);
        UserSettingsService::setUserSetting($label, 'b', self::USER, false, false);

        $this->assertSame('a', $this->storedValue($label, self::USER));
        $this->assertNull($this->storedValue($label, 0));
    }

    #[Test]
    public function removingDeletesOnlyThatUsersRow(): void
    {
        $label = $this->prefix . 'remove';
        UserSettingsService::setUserSetting($label, 'a', self::USER);
        UserSettingsService::removeUserSetting($label, self::USER);

        $this->assertNull($this->storedValue($label, self::USER));
        $this->assertSame('a', $this->storedValue($label, 0));
    }

    #[Test]
    public function theSessionUserIsTheDefault(): void
    {
        $label = $this->prefix . 'session';
        UserSettingsService::setUserSetting($label, 'x', createDefault: false);

        $this->assertSame('x', $this->storedValue($label, self::USER));
        $this->assertSame('x', UserSettingsService::getUserSetting($label));
        $this->assertTrue(UserSettingsService::checkUserSetting($label, 'x'));
    }

    #[Test]
    public function prevSettingStoresAndReturnsTheInitialValue(): void
    {
        $value = UserSettingsService::prevSetting($this->prefix, 'uss_test_not_posted', 'prev', 'init');

        $this->assertSame('init', $value);
        $this->assertSame('init', $this->storedValue($this->prefix . 'prev', self::USER));
        $this->assertSame('init', UserSettingsService::prevSetting($this->prefix, 'uss_test_not_posted', 'prev', 'other'));
    }

    #[Test]
    public function expandSettingFollowsTheGlobalUntilTheUserChooses(): void
    {
        $page = $this->prefix . 'page';
        $sibling = $this->prefix . 'sibling';
        OEGlobalsBag::getInstance()->set('expand_form', true);

        $this->assertSame('1', UserSettingsService::collectAndOrganizeExpandSetting([$page, $sibling]));
        $this->assertSame('1', $this->storedValue($sibling, self::USER));

        UserSettingsService::setUserSetting($page, '0');
        $this->assertSame('0', UserSettingsService::collectAndOrganizeExpandSetting([$page]));
    }

    private function storedValue(string $label, int $user): ?string
    {
        $value = QueryUtils::fetchSingleValue(
            'SELECT `setting_value` FROM `user_settings` WHERE `setting_user` = ? AND `setting_label` = ?',
            'setting_value',
            [$user, $label]
        );
        return is_string($value) ? $value : null;
    }
}
