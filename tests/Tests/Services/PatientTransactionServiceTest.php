<?php

/**
 * PatientTransactionService Integration Tests
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Lavoy <david@p.industries>
 * @author    Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @copyright Copyright (c) 2026 P Industries
 * @copyright Copyright (c) 2026 Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\PatientTransactionService;
use OpenEMR\Services\ReferralFormLoaded;
use OpenEMR\Services\ReferralTaskService;
use OpenEMR\Services\UserService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class PatientTransactionServiceTest extends TestCase
{
    private const TEST_PID = 9876502;

    // Higher than any autoincrement `transactions`.`id` a test database reaches.
    private const UNKNOWN_ID = 999999999999;

    private PatientTransactionService $service;

    private SessionInterface $session;

    protected function setUp(): void
    {
        $this->service = new PatientTransactionService();
        $this->session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->session->set('authUser', 'admin');
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            "DELETE `lbt_data` FROM `lbt_data` JOIN `transactions` ON `transactions`.`id` = `lbt_data`.`form_id` WHERE `transactions`.`pid` = ?",
            [self::TEST_PID]
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM `transactions` WHERE `pid` = ?", [self::TEST_PID]);
        $this->session->clear();
    }

    #[Test]
    public function insertSavesTheReferralForm(): void
    {
        $result = $this->service->insert(self::TEST_PID, [
            'type' => 'LBTref',
            'groupname' => 'Default',
            'body' => 'test-fixture referral body',
            'referralDate' => '2026-01-15',
            'referDiagnosis' => 'ICD10:E11.9',
            'referByNpi' => '',
            'referToNpi' => '',
            'riskLevel' => 'Low',
            'includeVitals' => '1',
            'authorization' => '',
            'visits' => '',
            'validFrom' => '',
            'validThrough' => '',
        ]);

        $this->assertIsArray($result);
        $this->assertIsNumeric($result['id']);
        $this->assertGreaterThan(0, $result['id']);
        $this->assertSame($result['id'], $result['form_id']);

        $body = QueryUtils::fetchSingleValue(
            "SELECT `field_value` FROM `lbt_data` WHERE `form_id` = ? AND `field_id` = 'body'",
            'field_value',
            [$result['id']]
        );
        $this->assertSame('test-fixture referral body', $body);
    }

    /**
     * A saved referral goes to the referral Task service the service was given, with the user of
     * the session it was given (#14710).
     */
    #[Test]
    public function aSavedReferralGoesToItsReferralTaskService(): void
    {
        $tasks = new class (new UserService()) extends ReferralTaskService {
            /** @var list<array{int, ?int}> */
            public array $calls = [];

            public function afterSave(int $transactionId, ?int $userId, ?ReferralFormLoaded $loaded = null): ?string
            {
                $this->calls[] = [$transactionId, $userId];
                return null;
            }
        };
        $service = new PatientTransactionService($tasks);
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUserID', 7);
        $service->setSession($session);
        $referral = [
            'type' => 'LBTref', 'groupname' => 'Default', 'body' => 'test-fixture referral body', 'referralDate' => '2026-01-15',
            'referDiagnosis' => '', 'referByNpi' => '', 'referToNpi' => '', 'riskLevel' => 'Low', 'includeVitals' => '0',
            'authorization' => '', 'visits' => '', 'validFrom' => '', 'validThrough' => '',
        ];

        $saved = $service->insert(self::TEST_PID, $referral);
        $this->assertIsArray($saved);
        $this->assertIsNumeric($saved['id']);
        $service->update($saved['id'], $referral);

        $this->assertSame([[(int)$saved['id'], 7], [(int)$saved['id'], 7]], $tasks->calls, 'once when saved, once when updated');
    }

    /**
     * Writes a transactions row directly, bypassing the code under test.
     */
    private function insertTransactionRow(string $title, string $date, string $user, string $groupname, int $authorized): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO `transactions` (`date`, `title`, `pid`, `user`, `groupname`, `authorized`) VALUES (?, ?, ?, ?, ?, ?)",
            [$date, $title, self::TEST_PID, $user, $groupname, $authorized]
        );
    }

    /**
     * Writes an lbt_data row directly, bypassing the code under test.
     */
    private function insertLbtField(int $formId, string $fieldId, string $fieldValue): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `lbt_data` (`form_id`, `field_id`, `field_value`) VALUES (?, ?, ?)",
            [$formId, $fieldId, $fieldValue]
        );
    }

    /**
     * Reads a transactions row directly, bypassing the code under test.
     *
     * @return array<mixed>
     */
    private function fetchTransactionRow(int $id): array
    {
        $row = QueryUtils::querySingleRow("SELECT * FROM `transactions` WHERE `id` = ?", [$id]);
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * Casts a raw DB column value to string for assertion comparisons; '' when it is not scalar.
     */
    private function asString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Calls a deprecated .inc.php function with its notice collected instead of thrown, checks the
     * notice, and returns the function's result.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function callDeprecated(string $notice, \Closure $call): mixed
    {
        $notices = [];
        $mode = Deprecation::$mode;
        Deprecation::$mode = DeprecationMode::Warning;
        set_error_handler(static function (int $errno, string $errstr) use (&$notices): bool {
            $notices[] = $errstr;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $result = $call();
        } finally {
            restore_error_handler();
            Deprecation::$mode = $mode;
        }
        $this->assertSame(["Deprecated: $notice"], $notices);

        return $result;
    }

    #[Test]
    public function getTransByIdMergesTheRowAndItsFormFields(): void
    {
        $id = $this->insertTransactionRow('LBTref', '2026-01-05 10:00:00', 'drA', 'groupA', 1);
        $this->insertLbtField($id, 'body', 'note body');
        $this->insertLbtField($id, 'refer_diag', 'diagnosis code');

        $row = PatientTransactionService::getTransById($id);

        $this->assertIsArray($row);
        $this->assertSame((string) $id, $this->asString($row['id']));
        $this->assertSame('LBTref', $row['title']);
        $this->assertSame((string) self::TEST_PID, $this->asString($row['pid']));
        $this->assertSame('drA', $row['user']);
        $this->assertSame('groupA', $row['groupname']);
        $this->assertSame('note body', $row['body']);
        $this->assertSame('diagnosis code', $row['refer_diag']);
    }

    #[Test]
    public function getTransByIdReturnsNullForAnUnknownId(): void
    {
        $this->assertNull(PatientTransactionService::getTransById(self::UNKNOWN_ID));
    }

    #[Test]
    public function getTransByPidReturnsAnEmptyListForAnUnknownPid(): void
    {
        $this->assertSame([], PatientTransactionService::getTransByPid(self::TEST_PID));
    }

    #[Test]
    public function getTransByPidListsTheMostRecentFirstWithItsFormFields(): void
    {
        $idOld = $this->insertTransactionRow('Older', '2026-01-01 08:00:00', 'drA', 'groupA', 0);
        $idNew = $this->insertTransactionRow('Newer', '2026-02-01 08:00:00', 'drB', 'groupB', 1);
        $this->insertLbtField($idOld, 'body', 'old body');
        $this->insertLbtField($idNew, 'body', 'new body');

        $rows = PatientTransactionService::getTransByPid(self::TEST_PID);

        $this->assertSame(
            [[(string) $idNew, 'Newer', 'new body'], [(string) $idOld, 'Older', 'old body']],
            array_map(fn(array $row): array => [$this->asString($row['id']), $row['title'], $row['body']], $rows)
        );
    }

    /**
     * @deprecated since 8.7.0; delete this test with getTransById().
     */
    #[Test]
    public function legacyGetTransByIdTakesColumnsAndReturnsFalseForAnUnknownId(): void
    {
        $notice = 'getTransById() is deprecated; use ' . PatientTransactionService::class . '::getTransById().';
        $id = $this->insertTransactionRow('LBTref', '2026-01-05 10:00:00', 'drA', 'groupA', 1);
        $this->insertLbtField($id, 'body', 'note body');

        $this->assertSame(
            PatientTransactionService::getTransById($id),
            $this->callDeprecated($notice, static fn(): mixed => getTransById($id))
        );
        $row = $this->callDeprecated($notice, static fn(): mixed => getTransById($id, 'id, title'));
        $this->assertIsArray($row);
        $this->assertSame(['id', 'title', 'body'], array_keys($row));
        $this->assertFalse($this->callDeprecated($notice, static fn(): mixed => getTransById(self::UNKNOWN_ID)));
    }

    /**
     * @deprecated since 8.7.0; delete this test with getTransByPid().
     */
    #[Test]
    public function legacyGetTransByPidTakesColumns(): void
    {
        $notice = 'getTransByPid() is deprecated; use ' . PatientTransactionService::class . '::getTransByPid().';
        $this->insertTransactionRow('Older', '2026-01-01 08:00:00', 'drA', 'groupA', 0);
        $id = $this->insertTransactionRow('Newer', '2026-02-01 08:00:00', 'drB', 'groupB', 1);
        $this->insertLbtField($id, 'body', 'new body');

        $this->assertSame(
            PatientTransactionService::getTransByPid(self::TEST_PID),
            $this->callDeprecated($notice, static fn(): array => getTransByPid(self::TEST_PID))
        );
        $rows = $this->callDeprecated($notice, static fn(): array => getTransByPid(self::TEST_PID, 'id, title'));
        $this->assertCount(2, $rows);
        $this->assertIsArray($rows[0]);
        $this->assertSame(['id', 'title', 'body'], array_keys($rows[0]));
    }

    /**
     * The title and the body are stored as given. The function used to put the title into the SQL
     * text and to escape the body before binding it.
     *
     * @deprecated since 8.7.0; delete this test with newTransaction().
     */
    #[Test]
    public function legacyNewTransactionStoresQuotesAndTheSessionsUser(): void
    {
        $notice = 'newTransaction() is deprecated; use ' . PatientTransactionService::class . '::insert().';
        $this->session->set('authProvider', 'trans_test_group');

        $id = $this->callDeprecated(
            $notice,
            static fn(): mixed => newTransaction(self::TEST_PID, "it's C:\\tmp", "Patient's title", '1')
        );

        $this->assertIsInt($id);
        $row = PatientTransactionService::getTransById($id);
        $this->assertIsArray($row);
        $this->assertSame("Patient's title", $row['title']);
        $this->assertSame((string) self::TEST_PID, $this->asString($row['pid']));
        $this->assertSame('admin', $row['user']);
        $this->assertSame('trans_test_group', $row['groupname']);
        $this->assertSame('1', $this->asString($row['authorized']));
        $this->assertIsString($row['date']);
        $this->assertSame("it's C:\\tmp", $row['body']);
    }

    /**
     * `transactions`.`title`, `user` and `groupname` are NOT NULL: a missing value is stored as ''.
     *
     * @deprecated since 8.7.0; delete this test with newTransaction().
     */
    #[Test]
    public function legacyNewTransactionStoresMissingValuesAsEmptyStrings(): void
    {
        $notice = 'newTransaction() is deprecated; use ' . PatientTransactionService::class . '::insert().';
        $this->session->clear();

        $id = $this->callDeprecated($notice, static fn(): mixed => newTransaction(self::TEST_PID, 'body', null));

        $this->assertIsInt($id);
        $row = $this->fetchTransactionRow($id);
        $this->assertSame(
            ['title' => '', 'user' => '', 'groupname' => '', 'authorized' => '0'],
            ['title' => $row['title'], 'user' => $row['user'], 'groupname' => $row['groupname'], 'authorized' => $this->asString($row['authorized'])]
        );
    }

    /**
     * @deprecated since 8.7.0; delete this test with authorizeTransaction().
     */
    #[Test]
    public function legacyAuthorizeTransactionSetsTheFlagOfOneRow(): void
    {
        $notice = 'authorizeTransaction() is deprecated and has no replacement.';
        $id = $this->insertTransactionRow('LBTref', '2026-01-05 10:00:00', 'drA', 'groupA', 0);
        $other = $this->insertTransactionRow('LBTref', '2026-01-05 10:00:00', 'drA', 'groupA', 0);

        $this->callDeprecated($notice, static function () use ($id): void {
            authorizeTransaction($id);
        });
        $this->assertSame('1', $this->asString($this->fetchTransactionRow($id)['authorized']));
        $this->assertSame('0', $this->asString($this->fetchTransactionRow($other)['authorized']));

        $this->callDeprecated($notice, static function () use ($id): void {
            authorizeTransaction($id, '0');
        });
        $this->assertSame('0', $this->asString($this->fetchTransactionRow($id)['authorized']));
    }
}
