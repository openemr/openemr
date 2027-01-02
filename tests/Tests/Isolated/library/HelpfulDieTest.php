<?php

/**
 * Isolated tests for HelpfulDie()
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\library;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class HelpfulDieTest extends TestCase
{
    #[TestWith([null], 'unset')]
    #[TestWith([''])]
    #[TestWith(['0'])]
    public function testSqlErrorRespondsWithServerErrorAndDetails(?string $setting): void
    {
        $process = $this->runFixture($setting);

        $this->assertSame(1, $process->getExitCode());
        $output = $process->getOutput();
        $this->assertStringEndsWith('status=500', $output);
        $this->assertStringContainsString('Query Error', $output);
        $this->assertStringContainsString('query failed: SELECT &lt;b&gt;', $output);
        $this->assertStringContainsString('Unknown column', $output);
        $this->assertStringContainsString('helpful-die.php at ', $output);
    }

    #[TestWith(['1'])]
    #[TestWith(['2'], 'truthy but not a valid boolean')]
    #[TestWith(['off'], 'truthy but parses as false')]
    public function testSqlErrorHidesDetailsWhenConfigured(string $setting): void
    {
        $process = $this->runFixture($setting);

        $this->assertSame(1, $process->getExitCode());
        $output = $process->getOutput();
        $this->assertStringEndsWith('status=500', $output);
        $this->assertStringContainsString('Query Error', $output);
        $this->assertStringNotContainsString('SELECT', $output);
        $this->assertStringNotContainsString('Unknown column', $output);
        $this->assertStringNotContainsString('helpful-die.php', $output);
    }

    public function testEmitsADeprecationNotice(): void
    {
        $this->assertStringContainsString(
            'Notices: Deprecated: HelpfulDie() is deprecated; throw an exception instead.' . PHP_EOL,
            $this->runFixture(null)->getOutput(),
        );
    }

    private function runFixture(?string $setting): Process
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/fixtures/helpful-die.php',
            ...($setting === null ? [] : [$setting]),
        ]);
        $process->run();

        return $process;
    }
}
