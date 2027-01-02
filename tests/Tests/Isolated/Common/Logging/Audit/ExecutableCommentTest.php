<?php

/**
 * Tests which servers run the SQL inside an executable comment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Logging\Audit\ExecutableComment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExecutableCommentTest extends TestCase
{
    /**
     * @return array<string, array{'mariadb'|'mysql', int, string, bool}>
     */
    public static function commentProvider(): array
    {
        return [
            'mariadb ignores mysql 8.0 guard' => ['mariadb', 110809, '/*!80000 billing */', false],
            'mariadb ignores lowest mysql 5.7 guard' => ['mariadb', 120304, '/*!50700 billing */', false],
            'mariadb ignores highest mysql-only guard' => ['mariadb', 120304, '/*!99999 billing */', false],
            'mariadb runs guard below 5.7' => ['mariadb', 110809, '/*!50699 billing */', true],
            'mariadb runs its own six-digit guard' => ['mariadb', 110809, '/*!100000 billing */', true],
            'mariadb skips newer six-digit guard' => ['mariadb', 110809, '/*!120000 billing */', false],
            'mariadb runs M! comment in mysql range' => ['mariadb', 110809, '/*M!80000 billing */', true],
            'mariadb runs unversioned comment' => ['mariadb', 110809, '/*! billing */', true],
            'mysql runs older guard' => ['mysql', 80036, '/*!80000 billing */', true],
            'mysql skips newer guard' => ['mysql', 80036, '/*!80040 billing */', false],
            'mysql ignores M! comment' => ['mysql', 80036, '/*M! billing */', false],
        ];
    }

    /**
     * @param 'mariadb'|'mysql' $flavor
     */
    #[DataProvider('commentProvider')]
    public function testServerRunsComment(string $flavor, int $version, string $comment, bool $runs): void
    {
        self::assertSame($runs, ExecutableComment::runsOn($flavor, $version, $comment, 0));
    }

    public function testOffsetPointsAtTheComment(): void
    {
        $sql = '/* trace */ UPDATE /*!80000 billing */ users SET active = 1';
        $offset = strpos($sql, '/*!');
        self::assertIsInt($offset);

        self::assertFalse(ExecutableComment::runsOn('mariadb', 120304, $sql, $offset));
        self::assertTrue(ExecutableComment::runsOn('mysql', 80036, $sql, $offset));
    }
}
