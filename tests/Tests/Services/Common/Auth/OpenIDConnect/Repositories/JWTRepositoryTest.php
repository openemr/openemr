<?php

/**
 * JWTRepository against a real database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\OpenIDConnect\Repositories;

use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use PHPUnit\Framework\TestCase;

final class JWTRepositoryTest extends TestCase
{
    private const CLIENT = 'jwt-repo-test-client';
    private const OTHER_CLIENT = 'jwt-repo-test-other';

    private JWTRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new JWTRepository();
        $this->deleteTestRows();
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows();
    }

    public function testLookupAtTheCurrentTimeFindsOnlyRecordsStillInForce(): void
    {
        $now = time();
        $this->repository->saveJwtHistory('in-force', self::CLIENT, $now + 3600);
        $this->repository->saveJwtHistory('expired', self::CLIENT, $now - 3600);

        self::assertCount(1, $this->repository->getClientJwtGrantHistory(self::CLIENT, 'in-force', $now));
        self::assertSame([], $this->repository->getClientJwtGrantHistory(self::CLIENT, 'expired', $now));
        self::assertCount(1, $this->repository->getClientJwtGrantHistory(self::CLIENT, 'expired'));
    }

    public function testLookupAtTheStoredExpiryDoesNotFindTheRecord(): void
    {
        // Why UniqueID looks up at the current time rather than the token's exp.
        $exp = time() + 3600;
        $this->repository->saveJwtHistory('boundary', self::CLIENT, $exp);

        self::assertSame([], $this->repository->getClientJwtGrantHistory(self::CLIENT, 'boundary', $exp));
    }

    public function testARecordWithNoExpiryStaysInForce(): void
    {
        self::assertTrue($this->repository->saveJwtHistory('no-exp', self::CLIENT, null));

        self::assertCount(1, $this->repository->getClientJwtGrantHistory(self::CLIENT, 'no-exp', time()));
    }

    public function testSavingAJtiTheClientAlreadyRecordedReturnsFalse(): void
    {
        $exp = time() + 3600;

        self::assertTrue($this->repository->saveJwtHistory('once', self::CLIENT, $exp));
        self::assertFalse($this->repository->saveJwtHistory('once', self::CLIENT, $exp));
        self::assertCount(1, $this->repository->getClientJwtGrantHistory(self::CLIENT, 'once'));
    }

    public function testTheTableRefusesASecondRowForTheSameClientAndJti(): void
    {
        // A lookup-then-insert without the unique key would pass the test
        // above, yet let two concurrent requests each insert a row. Only the
        // key makes the database pick one, so check the key itself.
        $insert = 'INSERT INTO jwt_grant_history (jti, client_id, jti_exp, creation_date) VALUES (?, ?, NULL, NOW())';
        QueryUtils::sqlStatementThrowException($insert, ['raced', self::CLIENT], true);

        $this->expectException(SqlQueryException::class);
        QueryUtils::sqlStatementThrowException($insert, ['raced', self::CLIENT], true);
    }

    public function testEachClientHasItsOwnJtis(): void
    {
        $exp = time() + 3600;

        self::assertTrue($this->repository->saveJwtHistory('shared', self::CLIENT, $exp));
        self::assertSame([], $this->repository->getClientJwtGrantHistory(self::OTHER_CLIENT, 'shared', time()));
        self::assertTrue($this->repository->saveJwtHistory('shared', self::OTHER_CLIENT, $exp));
    }

    public function testJtisThatDifferOnlyInCaseAreDistinct(): void
    {
        $exp = time() + 3600;

        self::assertTrue($this->repository->saveJwtHistory('MixedCase', self::CLIENT, $exp));
        self::assertTrue($this->repository->saveJwtHistory('mixedcase', self::CLIENT, $exp));
    }

    public function testLongJtisSharingAPrefixAreStoredWhole(): void
    {
        $prefix = str_repeat('a', 300);
        $first = $prefix . str_repeat('b', 200);
        $second = $prefix . str_repeat('c', 200);

        self::assertTrue($this->repository->saveJwtHistory($first, self::CLIENT, time() + 3600));
        self::assertTrue($this->repository->saveJwtHistory($second, self::CLIENT, time() + 3600));
        $rows = $this->repository->getClientJwtGrantHistory(self::CLIENT, $first);
        self::assertCount(1, $rows);
        self::assertSame($first, $rows[0]['jti']);
    }

    public function testSavingAJtiLongerThanTheColumnReturnsFalseAndStoresNothing(): void
    {
        self::assertFalse(
            $this->repository->saveJwtHistory(str_repeat('x', JWTRepository::MAX_JTI_LENGTH + 1), self::CLIENT, time() + 3600),
        );
        self::assertSame([], QueryUtils::fetchRecords('SELECT id FROM jwt_grant_history WHERE client_id = ?', [self::CLIENT]));
    }

    public function testPurgeDeletesOnlyRecordsExpiredLongerThanTheGracePeriod(): void
    {
        $now = time();
        $this->repository->saveJwtHistory('future', self::CLIENT, $now + 3600);
        $this->repository->saveJwtHistory('in-grace', self::CLIENT, $now - 60);
        $this->repository->saveJwtHistory('past-grace', self::CLIENT, $now - JWTRepository::PURGE_GRACE_SECONDS - 60);
        $this->repository->saveJwtHistory('no-exp', self::CLIENT, null);

        $this->repository->purgeExpired();

        self::assertSame(['future', 'in-grace', 'no-exp'], $this->storedJtis());
    }

    public function testThePurgeRunsAsAnActiveHourlyBackgroundService(): void
    {
        $service = QueryUtils::querySingleRow(
            'SELECT `active`, `execute_interval`, `function`, `require_once` FROM background_services WHERE `name` = ?',
            ['JWT_Grant_History_Purge'],
        );
        self::assertIsArray($service);
        self::assertEquals(1, $service['active']);
        self::assertEquals(60, $service['execute_interval']);
        self::assertNull($service['require_once']);
        $function = $service['function'];
        self::assertIsString($function);
        self::assertIsCallable($function);

        $this->repository->saveJwtHistory('past-grace', self::CLIENT, time() - JWTRepository::PURGE_GRACE_SECONDS - 60);
        $function();

        self::assertSame([], $this->storedJtis());
    }

    /**
     * @return list<string>
     */
    private function storedJtis(): array
    {
        $rows = QueryUtils::fetchRecords('SELECT jti FROM jwt_grant_history WHERE client_id = ? ORDER BY jti', [self::CLIENT]);
        return array_map(static function (array $row): string {
            $jti = $row['jti'];
            self::assertIsString($jti);
            return $jti;
        }, $rows);
    }

    private function deleteTestRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM jwt_grant_history WHERE client_id IN (?, ?)',
            [self::CLIENT, self::OTHER_CLIENT],
        );
    }
}
