<?php

/**
 * Saving the Fax/SMS mail setup with a blank password keeps the saved one, because the form
 * doesn't show it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\FaxSMS;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\FaxSMS\Service\CredentialsRepository;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../../interface/modules/custom_modules/oe-module-faxsms/src/Service/CredentialsRepository.php';

final class EmailSetupPasswordTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    /** High enough not to meet a real user. */
    private const OWNER = 990421;

    private CredentialsRepository $repository;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!QueryUtils::existsTable('module_faxsms_credentials')) {
            // @codeCoverageIgnoreStart
            // The module's tables exist only where it is installed.
            $install = new SQLUpgradeService();
            $install->setRenderOutputToScreen(false);
            $install->setThrowExceptionOnError(true);
            $install->upgradeFromSqlFile('table.sql', dirname(__DIR__, 5) . self::MODULE_DIR);
            // @codeCoverageIgnoreEnd
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $this->repository = new CredentialsRepository();
        $this->repository->storeEmailSetup(self::OWNER, ['smtp_host' => 'old.example.invalid', 'smtp_password' => 'saved-password']);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testBlankPasswordKeepsTheSavedOne(): void
    {
        $this->repository->storeEmailSetup(self::OWNER, ['smtp_host' => 'new.example.invalid', 'smtp_password' => '']);

        $setup = $this->repository->loadEmailSetup(self::OWNER);
        $this->assertSame('new.example.invalid', $setup['smtp_host']);
        $this->assertSame('saved-password', $setup['smtp_password']);
    }

    public function testNewPasswordReplacesTheSavedOne(): void
    {
        $this->repository->storeEmailSetup(self::OWNER, ['smtp_host' => 'old.example.invalid', 'smtp_password' => 'new-password']);

        $this->assertSame('new-password', $this->repository->loadEmailSetup(self::OWNER)['smtp_password']);
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `module_faxsms_credentials` WHERE `auth_user` = ?', [self::OWNER]);
    }
}
