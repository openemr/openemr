<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import;

use OpenEMR\Modules\EhiExporter\Import\Source\CsvOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class CsvOptionsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ModuleAutoloader::register();
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidOptionsProvider(): array
    {
        return [
            'empty delimiter' => ['', '"', 'UTF-8'],
            'two-character delimiter' => [',,', '"', 'UTF-8'],
            'empty enclosure' => [',', '', 'UTF-8'],
            'delimiter equals enclosure' => ['"', '"', 'UTF-8'],
            'unknown encoding' => [',', '"', 'NOT-AN-ENCODING'],
        ];
    }

    #[DataProvider('invalidOptionsProvider')]
    public function testRejectsInvalidOptions(string $delimiter, string $enclosure, string $encoding): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CsvOptions($delimiter, $enclosure, $encoding);
    }

    public function testReadsBackslashTAsATab(): void
    {
        self::assertSame("\t", CsvOptions::fromCommandLine('\t', '"', 'UTF-8')->delimiter);
    }

    public function testKnowsUtf8InEitherSpelling(): void
    {
        self::assertTrue((new CsvOptions(encoding: 'utf8'))->isUtf8());
        self::assertTrue((new CsvOptions())->isUtf8());
        self::assertFalse((new CsvOptions(encoding: 'Windows-1252'))->isUtf8());
    }
}
