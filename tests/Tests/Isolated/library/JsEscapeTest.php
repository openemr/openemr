<?php

/**
 * A literal written by js_escape() stays inside its script element and keeps its value.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\library;

use Dom\HTMLDocument;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../library/htmlspecialchars.inc.php';

final class JsEscapeTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function texts(): array
    {
        return [
            'plain text' => ['Plan: rest & ice'],
            'quotes' => ['He said "it\'s fine"'],
            'closing script tag' => ['</script><b>after</b>'],
            'unclosed comment and script tag' => ['<!--<script>'],
        ];
    }

    #[DataProvider('texts')]
    public function testLiteralStaysInsideItsScriptElement(string $text): void
    {
        $literal = js_escape($text);
        self::assertSame($text, Json::decode($literal));

        $page = HTMLDocument::createFromString(
            '<!DOCTYPE html><title>t</title><body><script>var v = ' . $literal . ';</script><p id="after">after</p></body>'
        );
        self::assertSame('after', $page->getElementById('after')?->textContent);
        self::assertSame('var v = ' . $literal . ';', $page->querySelector('script')?->textContent);
    }

    public function testInvalidUtf8BecomesTheReplacementCharacter(): void
    {
        self::assertSame("ab\u{FFFD}", Json::decode(js_escape("ab\xC3")));
    }
}
