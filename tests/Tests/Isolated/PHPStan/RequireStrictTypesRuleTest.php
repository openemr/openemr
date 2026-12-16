<?php

/**
 * Tests for RequireStrictTypesRule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan;

use OpenEMR\PHPStan\Rules\RequireStrictTypesRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<RequireStrictTypesRule>
 */
final class RequireStrictTypesRuleTest extends RuleTestCase
{
    private const DATA_DIR = __DIR__ . '/data/strict_types/';

    private const EXPECTED_MESSAGE = 'File does not start with declare(strict_types=1).';

    private const EXPECTED_TIP = 'Add declare(strict_types=1); after the file header docblock. Do not add it to an existing file as part of an unrelated change: it changes how every call in the file coerces scalars.';

    protected function getRule(): RequireStrictTypesRule
    {
        return new RequireStrictTypesRule();
    }

    public function testAcceptsStrictTypes(): void
    {
        $this->analyse([self::DATA_DIR . 'with_strict_types.php'], []);
    }

    public function testAcceptsStrictTypesAfterShebang(): void
    {
        $this->analyse([self::DATA_DIR . 'shebang_with_strict_types.php'], []);
    }

    public function testFlagsMissingDeclaration(): void
    {
        $this->analyse(
            [self::DATA_DIR . 'without_strict_types.php'],
            [[self::EXPECTED_MESSAGE, 1, self::EXPECTED_TIP]],
        );
    }

    public function testFlagsStrictTypesTurnedOff(): void
    {
        $this->analyse(
            [self::DATA_DIR . 'strict_types_off.php'],
            [[self::EXPECTED_MESSAGE, 1, self::EXPECTED_TIP]],
        );
    }

    public function testFlagsOtherDeclare(): void
    {
        $this->analyse(
            [self::DATA_DIR . 'other_declare.php'],
            [[self::EXPECTED_MESSAGE, 1, self::EXPECTED_TIP]],
        );
    }
}
