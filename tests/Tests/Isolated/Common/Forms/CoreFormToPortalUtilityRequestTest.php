<?php

/**
 * CoreFormToPortalUtility reads isPortal and formOrigin from the query bag.
 *
 * isPatientPortalSession() lets a page skip the staff login, so these tests pin
 * which isPortal values count as a claim to be the portal.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms;

use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\Common\Forms\CoreFormToPortalUtility;
use OpenEMR\Common\Session\SessionWrapperFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Process\Process;

final class CoreFormToPortalUtilityRequestTest extends TestCase
{
    private SessionWrapperFactory $factory;
    private ?SessionInterface $savedSession = null;
    private DeprecationMode $savedMode;

    protected function setUp(): void
    {
        $this->savedMode = Deprecation::$mode;
        $this->factory = SessionWrapperFactory::getInstance();
        $activeSession = (new \ReflectionClass($this->factory))->getProperty('activeSession')->getValue($this->factory);
        $this->savedSession = $activeSession instanceof SessionInterface ? $activeSession : null;

        $session = new Session(new MockArraySessionStorage());
        $session->set('pid', 11);
        $session->set('patient_portal_onsite_two', 1);
        $this->factory->setActiveSession($session);
    }

    protected function tearDown(): void
    {
        Deprecation::$mode = $this->savedMode;
        (new \ReflectionClass($this->factory))->getProperty('activeSession')->setValue($this->factory, $this->savedSession);
    }

    /**
     * The denial ends the script, so it runs in its own process.
     */
    public function testAClaimWithoutAPortalLoginEndsTheRequest(): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->setActiveSession(
                new Symfony\Component\HttpFoundation\Session\Session(
                    new Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage(),
                ),
            );
            echo 'before';
            OpenEMR\Common\Forms\CoreFormToPortalUtility::isPatientPortalSession(
                new Symfony\Component\HttpFoundation\InputBag(['isPortal' => '1']),
            );
            echo 'after';
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script], dirname(__DIR__, 5));
        $process->mustRun();

        self::assertStringEndsWith('before', $process->getOutput());
    }

    /**
     * @param array<string, string|list<string>> $query
     */
    #[DataProvider('portalClaims')]
    public function testOnlyANonZeroIsPortalClaimsThePortalSession(array $query, bool $expected): void
    {
        self::assertSame($expected, CoreFormToPortalUtility::isPatientPortalSession((new Request($query))->query));
    }

    /**
     * @param array<string, string|list<string>> $query
     */
    #[DataProvider('formOrigins')]
    public function testOnlyAPositiveFormOriginIsAnotherPortalPage(array $query, bool $expected): void
    {
        self::assertSame($expected, CoreFormToPortalUtility::isPatientPortalOther((new Request($query))->query));
    }

    /**
     * @param array<string, int|string>|null $query
     */
    #[DataProvider('deprecatedArguments')]
    public function testAnArrayStillWorksAndIsDeprecated(?array $query, bool $isPortalSession, bool $isPortalOther): void
    {
        Deprecation::$mode = DeprecationMode::Warning;
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $actual = [
                CoreFormToPortalUtility::isPatientPortalSession($query),
                CoreFormToPortalUtility::isPatientPortalOther($query),
            ];
        } finally {
            restore_error_handler();
        }

        self::assertSame([$isPortalSession, $isPortalOther], $actual);
        self::assertCount(2, $messages);
        self::assertStringContainsString('isPatientPortalSession() is deprecated', $messages[0]);
        self::assertStringContainsString('isPatientPortalOther() is deprecated', $messages[1]);
    }

    /**
     * @return array<string, array{array<string, string|list<string>>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function portalClaims(): array
    {
        return [
            'absent' => [[], false],
            'empty' => [['isPortal' => ''], false],
            'zero' => [['isPortal' => '0'], false],
            'text' => [['isPortal' => 'yes'], false],
            'an array' => [['isPortal' => ['1']], false],
            'one' => [['isPortal' => '1'], true],
            'a number with text after it' => [['isPortal' => '1x'], true],
        ];
    }

    /**
     * @return array<string, array{array<string, string|list<string>>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formOrigins(): array
    {
        return [
            'core, absent' => [[], false],
            'portal' => [['formOrigin' => '0'], false],
            'portal module' => [['formOrigin' => '1'], true],
            'portal dashboard' => [['formOrigin' => '2'], true],
            'an array' => [['formOrigin' => ['1']], false],
        ];
    }

    /**
     * @return array<string, array{array<string, int|string>|null, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function deprecatedArguments(): array
    {
        return [
            'null' => [null, false, false],
            'strings' => [['isPortal' => '1', 'formOrigin' => '1'], true, true],
            'integers' => [['isPortal' => 1, 'formOrigin' => 2], true, true],
        ];
    }
}
