<?php

/**
 * Who may open and save the Fax/SMS account credentials: users manage an account of their own,
 * and any other account takes the Setup Services permission.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\FaxSMS;

use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\FaxSMS\Controller\EmailClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CredentialManagementTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    /** High enough not to meet real users. */
    private const USER = 990431;
    private const OTHER_USER = 990432;

    private const PERMISSIONS_GLOBAL = 'oeenable_users_permissions';
    private const USE_PRIMARY = 'module_faxsms_use_primary';
    private const PRIMARY_USER = 'module_faxsms_primary_user';

    private mixed $restrictUsers;

    /** @var list<array<mixed>> */
    private array $savedGlobals = [];

    /** @var list<array<mixed>> */
    private array $savedSettings = [];

    /**
     * @codeCoverageIgnore PHPUnit runs setUpBeforeClass before coverage instrumentation starts.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('OpenEMR\\Modules\\FaxSMS\\', dirname(__DIR__, 5) . self::MODULE_DIR . '/src/');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->restrictUsers = OEGlobalsBag::getInstance()->get('oerestrict_users');
        $this->savedGlobals = QueryUtils::fetchRecords('SELECT `gl_name`, `gl_value` FROM `globals` WHERE `gl_name` = ?', [self::PERMISSIONS_GLOBAL]);
        $this->savedSettings = QueryUtils::fetchRecords('SELECT `setting_user`, `setting_label`, `setting_value` FROM `user_settings` WHERE `setting_label` = ?', [self::PRIMARY_USER]);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        foreach ($this->savedGlobals as $row) {
            $this->addGlobal($row['gl_value']);
        }
        foreach ($this->savedSettings as $row) {
            $this->addSetting($row['setting_user'], $row['setting_label'], $row['setting_value']);
        }
        OEGlobalsBag::getInstance()->set('oerestrict_users', $this->restrictUsers);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{bool, ?int, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function accounts(): iterable
    {
        yield 'individual accounts' => [true, null, 0, true];
        yield 'shared account' => [false, null, 0, false];
        yield 'individual accounts, using the primary user' => [true, self::OTHER_USER, 0, false];
        yield 'shared account, using the primary user' => [false, self::OTHER_USER, 0, false];
        yield 'the primary user' => [true, self::USER, 0, true];
        yield 'editing another user' => [true, null, self::OTHER_USER, false];
    }

    #[DataProvider('accounts')]
    public function testUsersManageOnlyTheirOwnAccount(bool $individual, ?int $primary, int $editing, bool $expected): void
    {
        $this->configure($individual, $primary);

        $this->assertSame($expected, $this->client($editing, false)->canManageCredentials());
    }

    #[DataProvider('accounts')]
    public function testTheSetupServicesPermissionCoversEveryAccount(bool $individual, ?int $primary, int $editing, bool $_): void
    {
        $this->configure($individual, $primary);

        $this->assertTrue($this->client($editing, true)->canManageCredentials());
    }

    private function configure(bool $individual, ?int $primary): void
    {
        OEGlobalsBag::getInstance()->set('oerestrict_users', $individual ? '1' : '0');
        $this->addGlobal('1');
        if ($primary !== null) {
            $this->addSetting(self::USER, self::USE_PRIMARY, '1');
            $this->addSetting($primary, self::PRIMARY_USER, '1');
        }
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `globals` WHERE `gl_name` = ?', [self::PERMISSIONS_GLOBAL]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `user_settings` WHERE `setting_label` = ?', [self::PRIMARY_USER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `user_settings` WHERE `setting_user` = ?', [self::USER]);
    }

    private function addGlobal(mixed $value): void
    {
        QueryUtils::sqlStatementThrowException('INSERT INTO `globals` (`gl_name`, `gl_value`) VALUES (?, ?)', [self::PERMISSIONS_GLOBAL, $value]);
    }

    private function addSetting(mixed $user, mixed $label, mixed $value): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `user_settings` (`setting_user`, `setting_label`, `setting_value`) VALUES (?, ?, ?)',
            [$user, $label, $value]
        );
    }

    private function client(int $editing, bool $setupServices): EmailClient
    {
        $client = self::getStubBuilder(EmailClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSession', 'verifyAcl'])
            ->getStub();
        $client->method('getSession')->willReturnMap([
            ['authUserID', null, self::USER],
            ['editingUser', null, $editing],
        ]);
        $client->method('verifyAcl')->willReturnMap([['admin', 'docs', '', $setupServices]]);
        return $client;
    }
}
