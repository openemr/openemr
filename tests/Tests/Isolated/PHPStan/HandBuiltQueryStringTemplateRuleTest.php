<?php

/**
 * Tests for HandBuiltQueryStringTemplateRule.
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
use OpenEMR\PHPStan\Rules\HandBuiltQueryStringTemplateRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<HandBuiltQueryStringTemplateRule>
 */
final class HandBuiltQueryStringTemplateRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new HandBuiltQueryStringTemplateRule();
    }

    public function testFlagsParametersEchoedIntoInlineHtml(): void
    {
        $message = static fn (string $key): string => sprintf('Query parameter "%s" is concatenated by hand.', $key);
        $this->analyse(
            [__DIR__ . '/data/hand_built_query_string_template.php.txt'],
            [
                [$message('id'), 20, HandBuiltQueryString::TIP],
                [$message('row'), 22, HandBuiltQueryString::TIP],
                [$message('(dynamic)'), 24, HandBuiltQueryString::TIP],
                [$message('document_id'), 27, HandBuiltQueryString::TIP],
                [$message('id'), 28, HandBuiltQueryString::TIP],
                [$message('(dynamic)'), 29, HandBuiltQueryString::TIP],
                [$message('order'), 31, HandBuiltQueryString::TIP],
            ],
        );
    }
}
