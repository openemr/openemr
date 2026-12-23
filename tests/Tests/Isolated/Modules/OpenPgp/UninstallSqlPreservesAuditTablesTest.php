<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class UninstallSqlPreservesAuditTablesTest extends TestCase
{
    public function testUninstallSqlDoesNotDropAuditTables(): void
    {
        $root = dirname(__DIR__, 5);
        $uninstall = file_get_contents($root . '/interface/modules/custom_modules/oe-module-openpgp/sql/uninstall.sql');
        self::assertIsString($uninstall);
        self::assertDoesNotMatchRegularExpression(
            '/^\s*DROP\s+TABLE/im',
            $uninstall,
            'uninstall.sql must retain openpgp_* audit tables'
        );

        $purge = file_get_contents($root . '/interface/modules/custom_modules/oe-module-openpgp/sql/purge-audit-tables.sql');
        self::assertIsString($purge);
        self::assertMatchesRegularExpression('/DROP\s+TABLE/i', $purge);
        self::assertStringContainsString('openpgp_keys', $purge);
        self::assertStringContainsString('openpgp_signatures', $purge);
        self::assertStringContainsString('openpgp_transfers', $purge);
    }
}
