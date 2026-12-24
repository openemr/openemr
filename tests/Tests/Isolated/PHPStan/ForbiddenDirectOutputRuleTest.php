<?php

/**
 * Tests for ForbiddenDirectOutputRule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan;

use OpenEMR\PHPStan\Rules\ForbiddenDirectOutputRule;
use OpenEMR\Tests\Isolated\PHPStan\data\Lookalikes;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ForbiddenDirectOutputRule>
 */
final class ForbiddenDirectOutputRuleTest extends RuleTestCase
{
    private const FIXTURE = __DIR__ . '/data/direct_output_usage.php';

    private const ECHO = 'echo is forbidden. Return output in a Response or render it with a Twig template.';

    private const PRINT = 'print is forbidden. Return output in a Response or render it with a Twig template.';

    private const HTML = 'Inline HTML outside a PHP block is forbidden. Render markup with a Twig template.';

    private const TIP = 'Return a Symfony\Component\HttpFoundation\Response from a controller, or render markup through a Twig template (OpenEMR\Common\Twig\TwigContainer). Console commands write to the Symfony Console OutputInterface.';

    /** @var list<string> */
    private array $exemptPathPrefixes = [];

    private ?string $projectRoot = null;

    /**
     * The fixture lives under tests/, which the shipped exemption list
     * skips, so the default instance under test carries no exemptions.
     */
    protected function getRule(): ForbiddenDirectOutputRule
    {
        return new ForbiddenDirectOutputRule(
            self::getContainer()->getByType(ReflectionProvider::class),
            $this->exemptPathPrefixes,
            $this->projectRoot,
        );
    }

    public function testFlagsEveryDirectOutputConstruct(): void
    {
        $this->analyse([self::FIXTURE], [
            [self::ECHO, 22, self::TIP],
            [self::ECHO, 23, self::TIP],
            [self::PRINT, 24, self::TIP],
            [self::PRINT, 25, self::TIP],
            ['printf() writes output directly and is forbidden. Build the string with sprintf() and return it in a Response or pass it to a template.', 26, self::TIP],
            ['vprintf() writes output directly and is forbidden. Build the string with vsprintf() and return it in a Response or pass it to a template.', 27, self::TIP],
            ['readfile() writes output directly and is forbidden. Send files with a Symfony BinaryFileResponse.', 28, self::TIP],
            ['fpassthru() writes output directly and is forbidden. Stream file contents with a Symfony StreamedResponse or BinaryFileResponse.', 29, self::TIP],
            ['header() sends response headers directly and is forbidden. Set headers on a Symfony Response ($response->headers->set(), HeaderUtils::makeDisposition() for Content-Disposition).', 30, self::TIP],
            ['http_response_code() sends response headers directly and is forbidden. Set the status on a Symfony Response (new Response($body, $status) or $response->setStatusCode()).', 31, self::TIP],
            [self::ECHO, 33, self::TIP],
            [self::HTML, 48, self::TIP],
            [self::ECHO, 49, self::TIP],
            [self::HTML, 51, self::TIP],
            [self::HTML, 57, self::TIP],
            [self::ECHO, 58, self::TIP],
        ]);
    }

    public function testSkipsNamespaceLocalFunctionsAndFirstClassCallables(): void
    {
        // Load the namespace-local functions so reflection knows them.
        require_once __DIR__ . '/data/direct_output_lookalike_functions.php';
        self::assertSame('title', Lookalikes\header('title'));
        self::assertSame(200, Lookalikes\http_response_code(200));

        $this->analyse([__DIR__ . '/data/direct_output_lookalikes.php.txt'], [
            ['header() sends response headers directly and is forbidden. Set headers on a Symfony Response ($response->headers->set(), HeaderUtils::makeDisposition() for Content-Disposition).', 30, self::TIP],
        ]);
    }

    public function testSkipsShebangOnFirstLineOnly(): void
    {
        $this->analyse([__DIR__ . '/data/direct_output_shebang.php'], [
            [self::HTML, 17, self::TIP],
        ]);
    }

    public function testExemptPathIsIgnored(): void
    {
        $this->exemptPathPrefixes = ['tests/Tests/Isolated/PHPStan/data/'];

        $this->analyse([self::FIXTURE], []);
    }

    public function testShippedExemptionsCoverTests(): void
    {
        $this->exemptPathPrefixes = ForbiddenDirectOutputRule::DEFAULT_EXEMPT_PATH_PREFIXES;

        $this->analyse([self::FIXTURE], []);
    }

    public function testTestsDirectoryBelowTheRootIsNotExempt(): void
    {
        // Treat the checkout's parent as the root, so the fixture's tests/ is nested.
        $this->exemptPathPrefixes = ForbiddenDirectOutputRule::DEFAULT_EXEMPT_PATH_PREFIXES;
        $this->projectRoot = dirname(__DIR__, 5);

        $this->analyse([__DIR__ . '/data/direct_output_shebang.php'], [
            [self::HTML, 17, self::TIP],
        ]);
    }
}
