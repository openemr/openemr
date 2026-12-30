<?php

/**
 * The C-CDA import command must not import another document than the one it was asked to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Command\CcdaImport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CcdaImportIsolatedTest extends TestCase
{
    #[Test]
    #[DataProvider('invalidIdProvider')]
    public function rejectsAnInvalidDocumentId(string $documentId): void
    {
        $tester = new CommandTester(new CcdaImport());

        $this->assertSame(Command::INVALID, $tester->execute(['--document_id' => $documentId, '--auth_name' => 'admin']));
        $this->assertStringContainsString('document_id parameter is missing or is not a document id', $tester->getDisplay());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidIdProvider(): array
    {
        return [
            'empty' => [''],
            'zero' => ['0'],
            'negative' => ['-5'],
            'fraction' => ['5.9'],
            'exponent' => ['1e3'],
            'text' => ['abc'],
        ];
    }
}
