<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc. <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Command;

use OpenEMR\Common\Command\GenerateAccessTokenCommand;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class GenerateAccessTokenCommandTest extends TestCase
{
    private string $clientId;

    protected function setUp(): void
    {
        $adminId = QueryUtils::fetchSingleValue('SELECT `id` FROM `users` WHERE `username` = ?', 'id', ['admin']);
        $this->assertIsNumeric($adminId);
        // A fresh install leaves this uuid empty until the first API sign-in
        UuidRegistry::createMissingUuidForRow('users', 'id', (int) $adminId);

        $this->clientId = 'generate-token-test-' . bin2hex(random_bytes(8));
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `oauth_clients` (`client_id`, `client_role`, `client_name`, `redirect_uri`, `scope`, `is_confidential`, `is_enabled`) VALUES (?, ?, ?, ?, ?, 1, 1)',
            [$this->clientId, 'user', 'Generate token test', 'https://example.com/callback', 'openid'],
            noLog: true
        );
    }

    protected function tearDown(): void
    {
        foreach (['oauth_trusted_user', 'api_refresh_token', 'api_token', 'oauth_clients'] as $table) {
            QueryUtils::sqlStatementThrowException("DELETE FROM `$table` WHERE `client_id` = ?", [$this->clientId], noLog: true);
        }
    }

    public function testOneRunSavesOneAccessToken(): void
    {
        $command = new GenerateAccessTokenCommand();
        $command->setGlobalsBag(OEGlobalsBag::getInstance());
        $tester = new CommandTester($command);
        $tester->setInputs(['admin', 'pass']);

        $exitCode = $tester->execute(['--client-id' => $this->clientId, '--scopes' => 'openid']);

        $this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        $tokens = QueryUtils::fetchTableColumn('SELECT `token` FROM `api_token` WHERE `client_id` = ?', 'token', [$this->clientId]);
        $this->assertCount(1, $tokens);
        $this->assertIsString($tokens[0]);
        $this->assertStringContainsString($tokens[0], $tester->getDisplay(), 'The saved token should be the one shown');
    }
}
