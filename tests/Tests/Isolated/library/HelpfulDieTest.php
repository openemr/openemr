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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class HelpfulDieTest extends TestCase
{
    public function testSqlErrorRespondsWithServerErrorAndDetails(): void
    {
        $process = $this->runFixture('show');

        $this->assertSame(1, $process->getExitCode());
        $output = $process->getOutput();
        $this->assertStringEndsWith('status=500', $output);
        $this->assertStringContainsString('Query Error', $output);
        $this->assertStringContainsString('query failed: SELECT &lt;b&gt;', $output);
        $this->assertStringContainsString('Unknown column', $output);
        $this->assertStringContainsString('helpful-die.php at ', $output);
    }

    public function testSqlErrorHidesDetailsWhenConfigured(): void
    {
        $process = $this->runFixture('hide');

        $this->assertSame(1, $process->getExitCode());
        $output = $process->getOutput();
        $this->assertStringEndsWith('status=500', $output);
        $this->assertStringContainsString('Query Error', $output);
        $this->assertStringNotContainsString('SELECT', $output);
        $this->assertStringNotContainsString('Unknown column', $output);
        $this->assertStringNotContainsString('helpful-die.php', $output);
    }

    private function runFixture(string $details): Process
    {
        $process = new Process([PHP_BINARY, __DIR__ . '/fixtures/helpful-die.php', $details]);
        $process->run();

        return $process;
    }
}
