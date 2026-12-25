<?php

/**
 * A module OpenEMR no longer ships must not load, even while the database still lists it as active.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core;

use Composer\Pcre\Preg;
use OpenEMR\Core\ModulesApplication;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('core')]
final class RetiredLaminasModulesTest extends TestCase
{
    private const PROJECT = __DIR__ . '/../../../..';

    #[Test]
    public function leavesOutRetiredModulesAndKeepsTheOrder(): void
    {
        $this->assertSame(
            ['Immunization', 'Documents', 'Carecoordination'],
            ModulesApplication::withoutRetiredLaminasModules(['Immunization', 'Documents', 'Ccr', 'Carecoordination'])
        );
    }

    /** Laminas throws for an active module with no code, so a fresh install must seed none. */
    #[Test]
    public function everySeededModuleHasCode(): void
    {
        $sql = file_get_contents(self::PROJECT . '/sql/database.sql');
        $this->assertIsString($sql);
        $this->assertGreaterThan(0, Preg::matchAll("/^INSERT INTO `modules` .* VALUES \\(\\d+, '(\\w+)'/m", $sql, $matches));
        foreach ($matches[1] as $module) {
            $this->assertFileExists(self::PROJECT . "/interface/modules/zend_modules/module/$module/Module.php");
        }
        $this->assertSame($matches[1], ModulesApplication::withoutRetiredLaminasModules($matches[1]));
    }
}
