<?php

/**
 * Database tests for saving the additional taxonomy codes of a user.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\UserTaxonomyService;
use PHPUnit\Framework\TestCase;

final class UserTaxonomyServiceTest extends TestCase
{
    private const USER_ID = 99990051;
    private const PRIMARY = '207Q00000X';

    private UserTaxonomyService $service;

    protected function setUp(): void
    {
        $this->cleanUp();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO users (id, username, active, authorized, taxonomy) VALUES (?, 'zq-taxonomy-test', 1, 0, ?)",
            [self::USER_ID, self::PRIMARY]
        );
        $this->service = new UserTaxonomyService();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM users_taxonomy WHERE user_id = ?', [self::USER_ID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [self::USER_ID]);
    }

    public function testAValidListReplacesTheStoredCodes(): void
    {
        $this->assertSame([], $this->service->saveExtras(self::USER_ID, ['207RC0000X', '208D00000X']));
        $this->assertSame(['207RC0000X', '208D00000X'], $this->service->getExtras(self::USER_ID));

        $this->assertSame([], $this->service->saveExtras(self::USER_ID, ['208D00000X']));
        $this->assertSame(['208D00000X'], $this->service->getExtras(self::USER_ID));
    }

    public function testAnInvalidCodeLeavesTheStoredListAlone(): void
    {
        $this->service->saveExtras(self::USER_ID, ['207RC0000X']);

        $invalid = $this->service->saveExtras(self::USER_ID, ['208D00000X', 'NOTACODE']);

        $this->assertSame(['NOTACODE'], $invalid);
        $this->assertSame(['207RC0000X'], $this->service->getExtras(self::USER_ID));
    }

    public function testBlankEntriesAreSkippedAndAnEmptyListClearsTheCodes(): void
    {
        $this->service->saveExtras(self::USER_ID, ['207RC0000X']);

        $this->assertSame([], $this->service->saveExtras(self::USER_ID, ['', '  ']));
        $this->assertSame([], $this->service->getExtras(self::USER_ID));
    }

    public function testThePrimaryCodeAndDuplicatesAreDroppedAndCodesAreUpperCased(): void
    {
        $this->service->saveExtras(self::USER_ID, ['207q00000x', '207rc0000x', '207RC0000X']);

        $this->assertSame(['207RC0000X'], $this->service->getExtras(self::USER_ID));
    }

    public function testTheOrderOfTheCodesIsKept(): void
    {
        $this->service->saveExtras(self::USER_ID, ['208D00000X', '207RC0000X', '208000000X']);

        $this->assertSame(['208D00000X', '207RC0000X', '208000000X'], $this->service->getExtras(self::USER_ID));
    }
}
