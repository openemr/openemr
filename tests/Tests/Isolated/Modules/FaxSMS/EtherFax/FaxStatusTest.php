<?php

/**
 * Isolated FaxStatus Test
 *
 * Pins how fromStatusResponse() parses an EtherFax status response: a
 * response with no FaxResult must not read as the default 0 (Success).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\FaxSMS\EtherFax;

use OpenEMR\Modules\FaxSMS\EtherFax\FaxStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The faxsms module's classes are not registered in the root composer
// autoloader, so pull in the files this test needs directly.
require_once __DIR__ . '/../../../../../../interface/modules/custom_modules/oe-module-faxsms/src/EtherFax/FaxState.php';
require_once __DIR__ . '/../../../../../../interface/modules/custom_modules/oe-module-faxsms/src/EtherFax/FaxStatus.php';

final class FaxStatusTest extends TestCase
{
    public function testAResponseWithAResultParses(): void
    {
        $status = FaxStatus::fromStatusResponse('{"FaxResult":3,"Message":"busy","JobId":"job-1"}');

        $this->assertInstanceOf(FaxStatus::class, $status);
        $this->assertSame(3, $status->FaxResult);
        $this->assertSame('busy', $status->Message);
        $this->assertSame('job-1', $status->JobId);
    }

    #[DataProvider('unreadableResponseProvider')]
    public function testAResponseWithoutAResultIsUnreadable(string $json): void
    {
        $this->assertNull(FaxStatus::fromStatusResponse($json));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unreadableResponseProvider(): array
    {
        return [
            'empty object' => ['{}'],
            'null' => ['null'],
            'list' => ['[0]'],
            'number' => ['0'],
            'invalid json' => ['{"FaxResult":'],
            'other fields only' => ['{"Message":"ok","JobId":"job-1"}'],
        ];
    }
}
