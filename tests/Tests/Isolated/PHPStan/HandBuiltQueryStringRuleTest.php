<?php

/**
 * Tests for HandBuiltQueryStringRule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan;

use OpenEMR\PHPStan\Rules\HandBuiltQueryString;
use OpenEMR\PHPStan\Rules\HandBuiltQueryStringRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<HandBuiltQueryStringRule>
 */
final class HandBuiltQueryStringRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new HandBuiltQueryStringRule();
    }

    public function testFlagsEachHandBuiltParameterOnce(): void
    {
        $message = static fn (string $key): string => sprintf('Query parameter "%s" is concatenated by hand.', $key);
        $this->analyse(
            [__DIR__ . '/data/hand_built_query_string.php.txt'],
            [
                [$message('id'), 22, HandBuiltQueryString::TIP],
                [$message('id'), 23, HandBuiltQueryString::TIP],
                [$message('pid'), 23, HandBuiltQueryString::TIP],
                [$message('raw'), 24, HandBuiltQueryString::TIP],
                [$message('(dynamic)'), 25, HandBuiltQueryString::TIP],
                [$message('(dynamic)'), 26, HandBuiltQueryString::TIP],
                [$message('document_id'), 37, HandBuiltQueryString::TIP],
                [$message('(dynamic)'), 69, HandBuiltQueryString::TIP],
                [$message('(dynamic)'), 70, HandBuiltQueryString::TIP],
                [$message('id'), 71, HandBuiltQueryString::TIP],
                [$message('id'), 72, HandBuiltQueryString::TIP],
                [$message('id'), 73, HandBuiltQueryString::TIP],
            ],
        );
    }
}
