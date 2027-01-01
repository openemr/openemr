<?php

/**
 * Revokes tokens in another process, so on another database connection, for a test to race.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\OpenIDConnect\Repositories;

use Composer\Pcre\Preg;
use Doctrine\DBAL\Connection;
use OpenEMR\Tests\Support\WebUserCommand;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

final readonly class RevocationProcess
{
    private Process $process;

    /**
     * @param 'client'|'user'|'user and client'|'token' $what
     */
    public function __construct(private string $what, string $clientId, string $userUuid = '', string $refreshTokenId = '')
    {
        $this->process = new Process(WebUserCommand::wrap(
            [PHP_BINARY, __DIR__ . '/fixtures/revoke-tokens.php', $what, $clientId, $userUuid, $refreshTokenId]
        ));
        $this->process->setTimeout(60);
        $this->process->start();
    }

    public function finish(): void
    {
        Assert::assertSame(0, $this->process->wait(), $this->process->getErrorOutput());
    }

    /**
     * Returns once the revocation has sent the statement that takes its first lock. The caller
     * holds that lock, so the revocation can't get any further until the caller commits.
     */
    public function waitUntilBlocked(Connection $connection): void
    {
        // Matched by connection, because MariaDB lists the statement without its bound values.
        $statement = match ($this->what) {
            'client' => '/FROM oauth_clients.*FOR UPDATE/is',
            'user' => '/^UPDATE.*users.*user_token_version/is',
            default => '/^UPDATE.*api_refresh_token/is',
        };
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && $this->process->isRunning()) {
            if (Preg::isMatch('/^connection=(\d+)$/m', $this->process->getOutput(), $matches)) {
                // MySQL 9.3 can't read information_schema.processlist while any listed statement
                // holds bytes that aren't valid text, as the user's binary UUID does (error 3854).
                $statements = array_column($connection->fetchAllAssociative('SHOW FULL PROCESSLIST'), 'Info', 'Id');
                $running = $statements[(int) $matches[1]] ?? null;
                if (is_string($running) && Preg::isMatch($statement, $running)) {
                    return;
                }
            }
            usleep(10000);
        }
        // @codeCoverageIgnoreStart
        // Defensive — reached only when the test fails, which is not exercised in normal CI.
        Assert::fail('The revocation did not wait: ' . $this->process->getErrorOutput());
        // @codeCoverageIgnoreEnd
    }
}
