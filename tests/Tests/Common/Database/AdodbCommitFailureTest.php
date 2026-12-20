<?php

/**
 * Database test for a connection lost before a transaction commits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Common\Database;

use Doctrine\DBAL\DriverManager;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class AdodbCommitFailureTest extends TestCase
{
    public function testDisconnectedCommitDoesNotReturnCallbackResult(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $options = DatabaseConnectionOptions::forSite($globals->getString('OE_SITE_DIR'));
        $other = DriverManager::getConnection($options->toDbalParams());
        $table = '`commit_failure_' . bin2hex(random_bytes(6)) . '`';
        $other->executeStatement("CREATE TABLE $table (`value` INT NOT NULL) ENGINE=InnoDB");
        $original = $globals->get('adodb');
        $hadSkipAuditLog = $globals->has('skipAuditLog');
        $originalSkipAuditLog = $globals->get('skipAuditLog');
        $connection = new \ADODB_mysqli_log();
        try {
            self::assertIsArray($original);
            if ($options->host === null || $options->port === null) {
                throw new \RuntimeException('The disconnect test requires a TCP database connection');
            }
            $connection->port = $options->port;
            self::assertTrue($connection->Connect($options->host, $options->user, $options->password, $options->dbname));
            $globals->set('adodb', ['db' => $connection]);
            $globals->set('skipAuditLog', true);
            $connectionId = QueryUtils::fetchSingleValue('SELECT CONNECTION_ID() AS id', 'id');
            self::assertIsNumeric($connectionId);
            $exception = null;
            $disconnected = false;
            try {
                QueryUtils::inOuterTransaction(static function () use ($other, $table, $connectionId, &$disconnected): int {
                    QueryUtils::sqlStatementThrowException("INSERT INTO $table (`value`) VALUES (1)", [], true);
                    $other->executeStatement('KILL CONNECTION ' . (int) $connectionId);
                    $disconnected = true;
                    return 123;
                });
            } catch (\RuntimeException $e) {
                $exception = $e;
            }

            self::assertTrue($disconnected);
            self::assertNotNull($exception, 'A lost connection must not return the callback result');
            self::assertContains($other->fetchOne("SELECT COUNT(*) FROM $table"), [0, '0']);
        } finally {
            $globals->set('adodb', $original);
            if ($hadSkipAuditLog) {
                $globals->set('skipAuditLog', $originalSkipAuditLog);
            } else {
                $globals->remove('skipAuditLog');
            }
            $connection->Close();
            $other->executeStatement("DROP TABLE $table");
            $other->close();
        }
    }
}
