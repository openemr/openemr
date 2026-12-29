<?php

/**
 * A code typed by hand cannot break the XML of a QRDA I export.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Qrda\Helpers;

use Mustache_Context;
use OpenEMR\Cqm\Qdm\Patient;
use OpenEMR\Services\Qrda\Cat1;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Cat1ViewTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function codes(): array
    {
        return [
            'a plain code' => ['170378007'],
            'a quote' => ['1"2'],
            'markup' => ['1"/><b a="'],
            'an ampersand' => ['1&2'],
        ];
    }

    #[DataProvider('codes')]
    public function testACodeKeepsTheXmlWellFormed(string $code): void
    {
        $attributes = (new Cat1(new Patient()))->code_and_codesystem(new Mustache_Context(['code' => $code, 'system' => '2.16.840.1.113883.6.96']));

        $xml = new \SimpleXMLElement('<value ' . $attributes . '/>');
        $this->assertSame($code, (string) $xml['code']);
        $this->assertSame('2.16.840.1.113883.6.96', (string) $xml['codeSystem']);
    }
}
