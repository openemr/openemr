<?php

/**
 * Isolated coverage for CouchDbDocumentPayload.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use OpenEMR\Documents\CouchDbDocumentPayload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[Group('isolated')]
final class CouchDbDocumentPayloadIsolatedTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function validPayloadProvider(): array
    {
        return [
            'string' => ['ciphertext-or-plaintext'],
            'empty string' => [''],
            'null' => [null],
            'false' => [false],
            'integer' => [1],
        ];
    }

    #[DataProvider('validPayloadProvider')]
    public function testRequireStringPayloadPassesScalarsAndNull(mixed $data): void
    {
        self::assertSame($data, CouchDbDocumentPayload::requireStringPayload($data));
    }

    public function testRequireStringPayloadRejectsArray(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CouchDB document data is not a string');

        CouchDbDocumentPayload::requireStringPayload(['not' => 'a string']);
    }

    public function testRequireStringPayloadRejectsObject(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CouchDB document data is not a string');

        CouchDbDocumentPayload::requireStringPayload(new stdClass());
    }
}
