<?php

/**
 * Check column nullability in generated PHPStan row types.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Command\GeneratePhpstanTypesCommand;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('isolated')]
final class GeneratePhpstanTypesCommandTest extends TestCase
{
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
                    checked INT CHECK (activity IS NOT NULL)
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
             *   checked: ?numeric-string
             * }
            PHPDOC, $tester->getDisplay());
    }
}
