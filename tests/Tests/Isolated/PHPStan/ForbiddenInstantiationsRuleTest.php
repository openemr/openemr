<?php

/**
 * Tests for ForbiddenInstantiationsRule (the PHPMailer entry).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan;

use OpenEMR\PHPStan\Rules\ForbiddenInstantiationsRule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ForbiddenInstantiationsRule>
 */
final class ForbiddenInstantiationsRuleTest extends RuleTestCase
{
    /**
     * Use the production instantiation rule when analyzing test fixtures.
     */
    protected function getRule(): ForbiddenInstantiationsRule
    {
        return new ForbiddenInstantiationsRule();
    }

    /**
     * Direct construction must remain permitted in the dedicated Twig container tests.
     */
    public function testAllowsTwigContainerConstructorTests(): void
    {
        $this->analyse([__DIR__ . '/../Common/Twig/TwigContainerIsolatedTest.php'], []);
    }

    /**
     * Direct construction must remain permitted in the SystemLogger test, since the container hands tests a NullLogger.
     */
    public function testAllowsSystemLoggerTest(): void
    {
        $this->analyse([__DIR__ . '/../Common/Logging/SystemLoggerTest.php'], []);
    }

    public function testFlagsPhpMailerAndLeavesOtherInstantiationsAlone(): void
    {
        $this->analyse(
            [__DIR__ . '/data/forbidden_instantiations_phpmailer_usage.php'],
            [
                [
                    'Direct instantiation of PHPMailer\PHPMailer\PHPMailer is discouraged. '
                        . 'Use MyMailer, which resolves the configured EMAIL_METHOD/SMTP settings instead.',
                    27,
                    'See library/classes/postmaster.php',
                ],
            ],
        );
    }
}
