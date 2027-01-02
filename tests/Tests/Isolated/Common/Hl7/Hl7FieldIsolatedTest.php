<?php

/**
 * Isolated tests for reading a component of an HL7 field.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Hl7;

use OpenEMR\Common\Hl7\Hl7Field;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Hl7FieldIsolatedTest extends TestCase
{
    #[Test]
    public function firstComponentIsTrimmedAndDropsAssigningAuthority(): void
    {
        $this->assertSame('4410023', Hl7Field::firstComponent(' 4410023 ^LAB', '^'));
        $this->assertSame('', Hl7Field::firstComponent('', '^'));
    }

    #[Test]
    public function explicitNullIsAnEmptyFirstComponent(): void
    {
        $this->assertSame('', Hl7Field::firstComponent('""', '^'));
        $this->assertSame('', Hl7Field::firstComponent('""^LAB', '^'));
    }
}
