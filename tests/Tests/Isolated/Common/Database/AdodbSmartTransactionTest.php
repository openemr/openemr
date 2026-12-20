<?php

/**
 * Tests for smart transaction commit failure reporting.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Database;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5) . '/vendor/adodb/adodb-php/adodb.inc.php';
require_once dirname(__DIR__, 5) . '/vendor/adodb/adodb-php/drivers/adodb-mysqli.inc.php';
require_once dirname(__DIR__, 5) . '/library/ADODB_mysqli_log.php';

final class AdodbSmartTransactionTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFailedCommitIsNotReportedAsSuccessful(): void
    {
        $GLOBALS['skipAuditLog'] = true;
        $connection = new SimulatedCommitConnection();
        $connection->fnExecute = static fn (): bool => false;
        $connection->StartTrans();

        self::assertFalse($connection->CompleteTrans());
        self::assertFalse($connection->_transOK);
        $connection->fnExecute = static fn (): \ADORecordSet_empty => new \ADORecordSet_empty();
        $connection->StartTrans();
        self::assertTrue($connection->CompleteTrans());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSuccessfulAndNestedCompletionsRemainSuccessful(): void
    {
        $GLOBALS['skipAuditLog'] = true;
        $connection = new SimulatedCommitConnection();
        $connection->fnExecute = static fn (): \ADORecordSet_empty => new \ADORecordSet_empty();
        $connection->StartTrans();
        $connection->StartTrans();

        self::assertTrue($connection->CompleteTrans());
        self::assertSame(0, $connection->commits);
        self::assertTrue($connection->CompleteTrans());
        self::assertSame(1, $connection->commits);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTransactionHelperThrowsInsteadOfReturningValueAfterCommitFailure(): void
    {
        define('OPENEMR_STATIC_ANALYSIS', true);
        require_once dirname(__DIR__, 5) . '/library/sql.inc.php';
        $GLOBALS['skipAuditLog'] = true;
        $connection = new SimulatedCommitConnection();
        $connection->fnExecute = static fn (): bool => false;
        OEGlobalsBag::getInstance()->set('adodb', ['db' => $connection]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The transaction could not be completed; its outcome may be unknown');
        QueryUtils::inOuterTransaction(static fn (): int => 123);
    }
}

/**
 * Simulates the mysqli driver's behavior of ignoring the COMMIT query result.
 */
final class SimulatedCommitConnection extends \ADODB_mysqli_log
{
    public int $commits = 0;

    public function BeginTrans(): bool
    {
        return true;
    }

    public function CommitTrans($ok = true): bool
    {
        ++$this->commits;
        $this->Execute('COMMIT');
        return true;
    }

    public function ErrorMsg(): string
    {
        return 'simulated failure';
    }

    public function ErrorNo(): int
    {
        return 2006;
    }
}
