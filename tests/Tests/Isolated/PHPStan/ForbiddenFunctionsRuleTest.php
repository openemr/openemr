<?php

/**
 * Tests for ForbiddenFunctionsRule (the `mail`, `preg_*` and `base64_decode` entries).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan;

use OpenEMR\PHPStan\Rules\ForbiddenFunctionsRule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ForbiddenFunctionsRule>
 */
final class ForbiddenFunctionsRuleTest extends RuleTestCase
{
    protected function getRule(): ForbiddenFunctionsRule
    {
        return new ForbiddenFunctionsRule();
    }

    public function testFlagsMailAndLeavesOrdinaryFunctionsAlone(): void
    {
        $this->analyse(
            [__DIR__ . '/data/forbidden_functions_mail_usage.php'],
            [
                [
                    'Use MyMailer instead of mail(), so sends respect the configured EMAIL_METHOD/SMTP settings.',
                    25,
                    'See library/classes/postmaster.php; $mail = new MyMailer(); $mail->addAddress(...); $mail->send();',
                ],
            ],
        );
    }

    public function testFlagsBase64DecodeAndLeavesBase64ClassAlone(): void
    {
        $message = 'Use ' . \ParagonIE\ConstantTime\Base64::class . '::decode() instead of base64_decode(), which returns false on bad input in strict mode and silently drops invalid characters otherwise.';
        $tip = 'Base64::decode($s, true) throws RangeException on bad input, including whitespace, which base64_decode() skips.';
        $this->analyse(
            [__DIR__ . '/data/forbidden_functions_base64_usage.php'],
            [
                [$message, 27, $tip],
                [$message, 28, $tip],
            ],
        );
    }

    public function testAllowsBase64DecodeInsideTheLenientWrapper(): void
    {
        $this->analyse([__DIR__ . '/../../../../src/Common/Utils/LenientBase64.php'], []);
    }

    public function testFlagsPregFunctionsAndLeavesPregClassAlone(): void
    {
        $tip = 'Preg methods throw Composer\Pcre\PcreException on error. Preg::isMatch() returns a bool, and Preg::match() always sets PREG_UNMATCHED_AS_NULL.';
        $this->analyse(
            [__DIR__ . '/data/forbidden_functions_preg_usage.php'],
            [
                [
                    'Use ' . \Composer\Pcre\Preg::class . '::split() instead of preg_split(), which signals errors by returning false or null.',
                    30,
                    $tip,
                ],
                [
                    'Use ' . \Composer\Pcre\Preg::class . '::replace() instead of preg_replace(), which signals errors by returning false or null.',
                    31,
                    $tip,
                ],
                [
                    'Use ' . \Composer\Pcre\Preg::class . '::match() instead of preg_match(), which signals errors by returning false or null.',
                    32,
                    $tip,
                ],
            ],
        );
    }

    public function testFlagsFilterInputFunctionsAndLeavesRequestBagsAlone(): void
    {
        $tip = 'Get the request with ' . \OpenEMR\Common\Http\CurrentRequest::class . '::get(), or take one as a constructor parameter. INPUT_GET -> $request->query, INPUT_POST -> $request->request, INPUT_COOKIE -> $request->cookies, INPUT_SERVER -> $request->server. getInt() and getString() throw BadRequestException on an array or a malformed value.';
        $this->analyse(
            [__DIR__ . '/data/forbidden_functions_filter_input_usage.php'],
            [
                [
                    'Read the Symfony Request input bags instead of filter_input(), which signals errors by returning false or null.',
                    28,
                    $tip,
                ],
                [
                    'Read the Symfony Request input bags instead of filter_input_array(), which signals errors by returning false or null.',
                    29,
                    $tip,
                ],
                [
                    'Read the Symfony Request input bags instead of filter_input(), which signals errors by returning false or null.',
                    30,
                    $tip,
                ],
                [
                    'Call has() on the Symfony Request input bag instead of filter_has_var(), which reads the raw input.',
                    31,
                    $tip,
                ],
            ],
        );
    }
}
