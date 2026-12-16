<?php

/**
 * FormReportRenderer finds a form's report through the injected locator.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\Common\Forms\FormLocator;
use OpenEMR\Common\Forms\FormReportRenderer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class FormReportRendererTest extends TestCase
{
    private const FORM_DIR = 'formreportrendererfixture';

    private string $reportFile = '';

    protected function setUp(): void
    {
        // A report.php stand-in that defines the form's report function and
        // prints its arguments, so the test can see the function ran.
        $this->reportFile = sys_get_temp_dir() . '/' . uniqid(self::FORM_DIR . '_', true) . '.php';
        $source = <<<'PHP'
            <?php
            function formreportrendererfixture_report($attendantId, $encounter, $columns, $formId)
            {
                echo implode(',', [$attendantId, $encounter, $columns, $formId]);
            }
            PHP;
        if (file_put_contents($this->reportFile, $source) === false) {
            self::fail('Could not write the report fixture.');
        }
    }

    protected function tearDown(): void
    {
        if (is_file($this->reportFile)) {
            unlink($this->reportFile);
        }
    }

    public function testRendersTheReportFileTheInjectedLocatorFinds(): void
    {
        $locator = $this->createMock(FormLocator::class);
        $locator->expects($this->once())
            ->method('findFile')
            ->with(self::FORM_DIR, 'report.php', 'encounter')
            ->willReturn($this->reportFile);

        $this->expectOutputString('7,42,2,99');

        (new FormReportRenderer($locator, new NullLogger()))
            ->renderReport(self::FORM_DIR, 'encounter', 7, 42, 2, 99);
    }
}
