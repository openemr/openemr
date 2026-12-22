<?php

/**
 * Isolated tests for the PHPStan table type alias generator
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Command\GeneratePhpstanTypesCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class GeneratePhpstanTypesCommandTest extends TestCase
{
    public function testGeneratedFileDeclaresStrictTypes(): void
    {
        $tester = new CommandTester(new GeneratePhpstanTypesCommand());

        $status = $tester->execute([
            'sql-file' => dirname(__DIR__, 5) . '/sql/database.sql',
            'tables' => ['users'],
        ]);

        $this->assertSame(Command::SUCCESS, $status);
        $display = $tester->getDisplay();
        $this->assertStringStartsWith("<?php\n", $display);
        $this->assertStringContainsString(" */\n\ndeclare(strict_types=1);\n\nnamespace OpenEMR\\Common\\Database;\n", $display);
        $this->assertStringContainsString('@phpstan-type UsersRow array{', $display);
    }
}
