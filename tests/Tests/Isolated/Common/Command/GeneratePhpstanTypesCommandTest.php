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

    public function testNotNullAppliesBeforeOrAfterOtherColumnAttributes(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'phpstan-types-');
        self::assertNotFalse($file);
        $tester = new CommandTester(new GeneratePhpstanTypesCommand());
        try {
            // sqruff cannot parse the parenthesized DEFAULT expression in this MySQL fixture.
            file_put_contents($file, <<<'MYSQL'
                CREATE TABLE sample (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    deleted TINYINT(4) DEFAULT '0' NOT NULL COMMENT 'flag',
                    activity TINYINT DEFAULT 1 not null,
                    calculated INT DEFAULT (1 + 1) NOT NULL,
                    code INT UNIQUE NOT NULL,
                    title VARCHAR(20) NOT NULL DEFAULT '',
                    optional INT DEFAULT 1,
                    note VARCHAR(20) DEFAULT 'NOT NULL',
                    checked INT CHECK (activity IS NOT NULL),
                    tag VARCHAR(20) DEFAULT '#' NOT NULL,
                    label VARCHAR(20) DEFAULT 'it''s #1' NOT NULL,
                    count_hint INT DEFAULT 0 /* # legacy */ NOT NULL,
                    history INT DEFAULT NULL # was NOT NULL
                );
                MYSQL);
            $exit = $tester->execute(['sql-file' => $file, 'tables' => ['sample']]);
        } finally {
            unlink($file);
        }

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        self::assertStringContainsString(<<<'PHPDOC'
             * @phpstan-type SampleRow array{
             *   id: numeric-string,
             *   deleted: numeric-string,
             *   activity: numeric-string,
             *   calculated: numeric-string,
             *   code: numeric-string,
             *   title: string,
             *   optional: ?numeric-string,
             *   note: ?string,
             *   checked: ?numeric-string,
             *   tag: string,
             *   label: string,
             *   count_hint: numeric-string,
             *   history: ?numeric-string
             * }
            PHPDOC, $tester->getDisplay());
    }
}
