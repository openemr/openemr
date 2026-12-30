<?php

/**
 * Isolated tests for NameCase: personal names in lowercase with each word capitalized.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Utils\NameCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameCaseTest extends TestCase
{
    /**
     * @return array<string, array{string, string}> the name, then the name capitalized
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function names(): array
    {
        return [
            'ASCII' => ['SMITH', 'Smith'],
            'two words' => ['MARY ANN', 'Mary Ann'],
            'two words split by a tab' => ["MARY\tANN", "Mary\tAnn"],
            'two words split by a carriage return' => ["MARY\rANN", "Mary\rAnn"],
            'two words split by a line feed' => ["MARY\nANN", "Mary\nAnn"],
            'two words split by a vertical tab' => ["MARY\vANN", "Mary\vAnn"],
            'two words split by a form feed' => ["MARY\fANN", "Mary\fAnn"],
            'two words split by a no-break space' => ["MARY\u{00A0}ANN", "Mary\u{00A0}Ann"],
            'an invalid UTF-8 byte' => ["MU\xD1OZ", 'Mu?oz'],
            'hyphen' => ['SMITH-JONES', 'Smith-Jones'],
            'slash' => ['SMITH/JONES', 'Smith/Jones'],
            'a letter after a digit' => ['BABY 2ND', 'Baby 2nd'],
            'apostrophe' => ["O'NEIL", "O'Neil"],
            'UTF-8 letters' => ['MUÑOZ', 'Muñoz'],
            'UTF-8 letter after an apostrophe' => ["D'ÉTIENNE", "D'Étienne"],
        ];
    }

    #[DataProvider('names')]
    public function testCapitalize(string $name, string $expected): void
    {
        self::assertSame($expected, NameCase::capitalize($name));
    }
}
