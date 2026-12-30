<?php

/**
 * Exercise install wizard heading diagnostics without a real browser.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Humanifest Bot
 * @copyright Copyright (c) 2026 Humanifest
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Acceptance;

use Facebook\WebDriver\Exception\StaleElementReferenceException;
use Facebook\WebDriver\Exception\TimeoutException;
use Facebook\WebDriver\Exception\WebDriverException;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\RemoteWebElement;
use Facebook\WebDriver\WebDriverWait;
use OpenEMR\Tests\Acceptance\Install\InstallWizardUiTest;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Panther\Client;
use Symfony\Component\Panther\ProcessManager\BrowserManagerInterface;

#[Group('isolated')]
final class InstallWizardHeadingTest extends TestCase
{
    private const URL = 'http://artifact.invalid/setup.php';
    private const SOURCE = '<html><body><h3>Step 2</h3></body></html>';
    private ?Client $client = null;

    protected function tearDown(): void
    {
        $this->client?->quit();
        $this->client = null;
    }

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function staleReads(): array
    {
        return [
            'locating the heading' => [true],
            'reading the heading text' => [false],
        ];
    }

    #[DataProvider('staleReads')]
    public function testStaleHeadingDoesNotMaskTimeoutContext(bool $staleWhileLocating): void
    {
        $heading = $this->createStub(RemoteWebElement::class);
        $heading->method('getText')->willThrowException(new StaleElementReferenceException('old heading'));
        $root = $this->createStub(RemoteWebElement::class);
        if ($staleWhileLocating) {
            $root->method('findElements')->willThrowException(new StaleElementReferenceException('old root'));
        } else {
            $root->method('findElements')->willReturn([$heading]);
        }

        $wait = $this->createStub(WebDriverWait::class);
        $wait->method('until')->willThrowException(new TimeoutException('heading wait expired'));
        $driver = $this->createMock(RemoteWebDriver::class);
        $driver->expects(self::once())->method('wait')->with(20, 250)->willReturn($wait);
        $driver->method('getPageSource')->willReturn(self::SOURCE);
        $driver->method('findElements')->willReturn([$root]);
        $this->openWithDriver($driver);

        try {
            $this->assertHeading();
        } catch (AssertionFailedError $failure) {
            self::assertStringContainsString('Step 3 failed', $failure->getMessage());
            self::assertStringContainsString('Expected h3 to contain: Step 3', $failure->getMessage());
            self::assertStringContainsString('Current URL: ' . self::URL, $failure->getMessage());
            self::assertStringContainsString('h3 became stale', $failure->getMessage());
            self::assertStringContainsString('Page source snippet:', $failure->getMessage());
            self::assertStringContainsString('headings: Step 2', $failure->getMessage());
            return;
        }

        self::fail('A heading timeout must remain a step-specific assertion failure.');
    }

    public function testSuccessfulWaitDoesNotReadTimeoutDiagnostics(): void
    {
        $wait = $this->createStub(WebDriverWait::class);
        $wait->method('until')->willReturn(true);
        $driver = $this->createMock(RemoteWebDriver::class);
        $driver->expects(self::once())->method('wait')->with(20, 250)->willReturn($wait);
        // Only the initial navigation reads source; a successful wait needs no diagnostics.
        $driver->expects(self::once())->method('getPageSource')->willReturn(self::SOURCE);
        $driver->method('findElements')->willReturn([]);
        $this->openWithDriver($driver);

        $this->assertHeading();
    }

    public function testDriverFailureStillPropagates(): void
    {
        $root = $this->createStub(RemoteWebElement::class);
        $root->method('findElements')->willThrowException(new WebDriverException('browser died'));
        $wait = $this->createStub(WebDriverWait::class);
        $wait->method('until')->willThrowException(new TimeoutException('heading wait expired'));
        $driver = $this->createMock(RemoteWebDriver::class);
        $driver->expects(self::once())->method('wait')->with(20, 250)->willReturn($wait);
        $driver->method('getPageSource')->willReturn(self::SOURCE);
        $driver->method('findElements')->willReturn([$root]);
        $this->openWithDriver($driver);

        $this->expectException(WebDriverException::class);
        $this->expectExceptionMessage('browser died');
        $this->assertHeading();
    }

    private function openWithDriver(RemoteWebDriver&MockObject $driver): void
    {
        $driver->method('getCapabilities')->willReturn(DesiredCapabilities::chrome());
        $driver->method('getCurrentURL')->willReturn(self::URL);
        $manager = $this->createStub(BrowserManagerInterface::class);
        $manager->method('start')->willReturn($driver);
        $this->client = new Client($manager);
        $this->client->get(self::URL);
    }

    private function assertHeading(): void
    {
        self::assertNotNull($this->client);
        $test = new InstallWizardUiTest('testAdminCanWalkSetupWizardEndToEnd');
        $method = new ReflectionMethod(InstallWizardUiTest::class, 'assertCurrentHeadingContains');
        $method->invoke($test, $this->client, 'Step 3', 'Step 3 failed');
    }
}
