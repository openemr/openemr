<?php

/**
 * Isolated ResultSourceDocumentLink Test
 *
 * A result row without a usable document id has no source link to show.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Procedure;

use OpenEMR\Services\Procedure\ResultSourceDocumentLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResultSourceDocumentLinkTest extends TestCase
{
    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableIdsProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'zero' => [0],
            'zero as string' => ['0'],
            'negative' => [-4],
            'not a number' => ['abc'],
            'array' => [[7]],
        ];
    }

    #[DataProvider('unusableIdsProvider')]
    public function testNoLinkWithoutAUsableDocumentId(mixed $documentId): void
    {
        $this->assertSame('', ResultSourceDocumentLink::html($documentId));
    }
}
