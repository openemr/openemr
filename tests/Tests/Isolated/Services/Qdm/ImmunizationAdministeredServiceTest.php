<?php

/**
 * A dose saved with a reason code reaches the eCQMs, with the reason when it is a code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Qdm;

use OpenEMR\Cqm\Qdm\BaseTypes\Code;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\Qdm\QdmRecord;
use OpenEMR\Services\Qdm\QdmRequestOne;
use OpenEMR\Services\Qdm\Services\ImmunizationAdministeredService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImmunizationAdministeredServiceTest extends TestCase
{
    /**
     * @return array<string, array{?string, ?Code}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reasons(): array
    {
        return [
            'a SNOMED code' => ['SNOMED-CT:170378007', new Code(['code' => '170378007', 'system' => '2.16.840.1.113883.6.96'])],
            'text that is not a code' => ['parent asked', null],
            'text with a colon' => ['parent asked: travel', null],
            'text with two colons' => ['parent asked: travel: June', null],
            'no reason' => ['', null],
            'never set' => [null, null],
        ];
    }

    #[DataProvider('reasons')]
    public function testADoseIsReadWhateverItsReason(?string $stored, ?Code $expected): void
    {
        $service = new ImmunizationAdministeredService(new QdmRequestOne('1'), new CodeTypesService());

        $dose = $service->makeQdmModel(new QdmRecord([
            'administered_date' => '2026-02-01 10:00:00',
            'cvx_code' => '03',
            'refusal_reason' => '',
            'reason_code' => $stored,
        ], 1, 1));

        $this->assertEquals($expected, $dose->reason);
        $this->assertNull($dose->negationRationale, 'a reason for giving a dose does not make it a refusal');
        $this->assertEquals([new Code(['code' => '03', 'system' => '2.16.840.1.113883.12.292'])], $dose->dataElementCodes);
    }
}
