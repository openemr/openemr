<?php

/**
 * Migration surface the create-table trait tests mock
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Migrations;

use Doctrine\DBAL\Schema\Table;

interface TestableCreateTableMigration
{
    public function runCreateTable(Table $table): void;

    /**
     * @param non-empty-string $column
     * @param non-empty-string ...$otherColumns
     */
    public function runAddPrimaryKey(Table $table, string $column, string ...$otherColumns): Table;

    /**
     * @return list<\Doctrine\Migrations\Query\Query>
     */
    public function getSql(): array;
}
