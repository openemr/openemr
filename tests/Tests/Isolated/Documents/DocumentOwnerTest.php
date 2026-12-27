<?php

/**
 * Isolated tests for the check that a document is stored and has an owner.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use OpenEMR\Documents\DocumentOwner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class DocumentOwnerTest extends TestCase
{
    /**
     * @return array<string, array{mixed, mixed, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function owners(): array
    {
        return [
            'a patient' => ['34', '12', true],
            'patient 0' => ['34', '0', true],
            'IDs as integers' => [34, 0, true],
            'a negative patient ID' => ['34', '-1', false],
            'no patient ID' => ['34', null, false],
            'an empty patient ID' => ['34', '', false],
            'a patient ID that is not a number' => ['34', 'x', false],
            'no document ID' => [null, '12', false],
        ];
    }

    #[DataProvider('owners')]
    public function testIsValid(mixed $documentId, mixed $patientId, bool $expected): void
    {
        $this->assertSame($expected, DocumentOwner::isValid($documentId, $patientId));
    }
}
