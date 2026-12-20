<?php

/**
 * Tests for layout storage column creation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Micky Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Micky Tomar
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Layouts;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Layouts\LayoutColumnManager;
use OpenEMR\Common\Logging\EventAuditLogger;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class LayoutColumnManagerTest extends TestCase
{
    protected function setUp(): void
    {
        class_alias(LayoutColumnQueryDouble::class, QueryUtils::class);
        LayoutColumnQueryDouble::$column = false;
        LayoutColumnQueryDouble::$statements = [];
    }

    public function testExistingColumnIsLeftUnchanged(): void
    {
        LayoutColumnQueryDouble::$column = ['COLUMN_NAME' => 'custom_field'];
        $audit = $this->createMock(EventAuditLogger::class);
        $audit->expects($this->never())->method('newEvent');
        $manager = new LayoutColumnManager('openemr', $this->createMock(SessionInterface::class), $audit);

        $manager->ensureExists('patient_data', 'custom_field');

        self::assertSame([], LayoutColumnQueryDouble::$statements);
        self::assertSame(['openemr', 'patient_data', 'custom_field'], LayoutColumnQueryDouble::$parameters);
    }

    public function testMissingColumnIsCreatedAndAudited(): void
    {
        $session = $this->createMock(SessionInterface::class);
        $session->method('get')->willReturnMap([['authUser', null, 'admin'], ['authProvider', null, 'group']]);
        $audit = $this->createMock(EventAuditLogger::class);
        $audit->expects($this->once())->method('newEvent')
            ->with('alter_table', 'admin', 'group', 1, 'patient_data ADD custom_field');
        $manager = new LayoutColumnManager('openemr', $session, $audit);

        $manager->ensureExists('patient_data', 'custom_field');

        self::assertSame(['ALTER TABLE `patient_data` ADD `custom_field` TEXT'], LayoutColumnQueryDouble::$statements);
    }

    public function testInvalidFieldCannotBeUsedAsAnIdentifier(): void
    {
        $audit = $this->createMock(EventAuditLogger::class);
        $audit->expects($this->never())->method('newEvent');
        $manager = new LayoutColumnManager('openemr', $this->createMock(SessionInterface::class), $audit);

        $this->expectException(\InvalidArgumentException::class);
        $manager->ensureExists('patient_data', 'field` INT');
    }
}

class LayoutColumnQueryDouble
{
    /** @var array<string, string>|false */
    public static array|false $column = false;
    /** @var list<string> */
    public static array $statements = [];
    /** @var list<string> */
    public static array $parameters = [];

    /** @param list<string> $parameters
     * @return array<string, string>|false
     */
    public static function querySingleRow(string $sql, array $parameters): array|false
    {
        self::$parameters = $parameters;
        return self::$column;
    }

    public static function escapeTableName(string $table): string
    {
        return "`$table`";
    }

    public static function sqlStatementThrowException(string $sql): void
    {
        self::$statements[] = $sql;
    }
}
