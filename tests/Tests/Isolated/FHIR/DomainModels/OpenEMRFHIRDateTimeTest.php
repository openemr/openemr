<?php

/**
 * OpenEMRFHIRDateTimeTest — serializing a FHIR dateTime through the domain-model extension trait.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\FHIR\DomainModels;

use OpenEMR\Common\Utils\Json;
use OpenEMR\FHIR\DomainModels\OpenEMRFHIRDateTime;
use OpenEMR\FHIR\R4\FHIRElement\FHIRDateTime;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OpenEMRFHIRDateTimeTest extends TestCase
{
    #[Test]
    public function itSerializesToTheSameValueAsFhirDateTime(): void
    {
        $value = '2020-01-01T10:30:00Z';

        $this->assertSame(
            (new FHIRDateTime($value))->jsonSerialize(),
            (new OpenEMRFHIRDateTime($value))->jsonSerialize(),
        );
    }

    #[Test]
    public function itEncodesAsAJsonString(): void
    {
        $this->assertSame('"2020-01-01"', Json::encode(new OpenEMRFHIRDateTime('2020-01-01')));
    }
}
