<?php

/**
 * Static query double for layout column manager tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Micky Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Micky Tomar
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Layouts;

final class LayoutColumnQueryDouble
{
    /** @var array<string, string>|false */
    public static array|false $column = false;
    /** @var list<string> */
    public static array $statements = [];
    /** @var list<string> */
    public static array $parameters = [];

    /**
     * @param list<string> $parameters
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
