<?php

/**
 * Isolated test: a claim run is refused before any claim is marked as billed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\BillingProcessor\BillingClaim;
use OpenEMR\Billing\BillingProcessor\BillingProcessor;
use OpenEMR\Billing\BillingProcessor\Tasks\AbstractGenerator;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHCFA;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHcfaPdf;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class GeneratorRefusalTest extends TestCase
{
    private string $site;
    private mixed $previousSite;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/claim-refusal-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->site . '/documents/edi');
        $globals = OEGlobalsBag::getInstance();
        $this->previousSite = $globals->get('OE_SITE_DIR');
        $globals->set('OE_SITE_DIR', $this->site);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('OE_SITE_DIR', $this->previousSite);
        (new Filesystem())->remove($this->site);
    }

    /**
     * @return array<string, array{class-string<AbstractGenerator>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function fileGenerators(): array
    {
        return [
            'X12' => [GeneratorX12::class],
            'CMS-1500 text' => [GeneratorHCFA::class],
            'CMS-1500 PDF' => [GeneratorHcfaPdf::class],
        ];
    }

    /**
     * @param class-string<AbstractGenerator> $class
     */
    #[DataProvider('fileGenerators')]
    public function testARunThatCannotSaveItsFileIsRefused(string $class): void
    {
        $claims = [$this->claim('1'), $this->claim('1')];
        $this->assertNull((new $class(BillingProcessor::NORMAL))->refusalReason($claims));

        (new Filesystem())->remove($this->site . '/documents/edi');

        $this->assertNotNull((new $class(BillingProcessor::NORMAL))->refusalReason($claims));
        // Validate Only saves no file.
        $this->assertNull((new $class(BillingProcessor::VALIDATE_ONLY))->refusalReason($claims));
    }

    /**
     * @return array<string, array{class-string<AbstractGenerator>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function singleEnvelopeGenerators(): array
    {
        return [
            'X12' => [GeneratorX12::class],
        ];
    }

    /**
     * @param class-string<AbstractGenerator> $class
     */
    #[DataProvider('singleEnvelopeGenerators')]
    public function testClaimsOfTwoPartnersAreRefused(string $class): void
    {
        $claims = [$this->claim('1'), $this->claim('2')];

        foreach ([BillingProcessor::NORMAL, BillingProcessor::VALIDATE_ONLY, BillingProcessor::VALIDATE_AND_CLEAR] as $action) {
            $this->assertNotNull((new $class($action))->refusalReason($claims), (string) $action);
        }
    }

    private function claim(string $partner): BillingClaim
    {
        $claim = $this->createStub(BillingClaim::class);
        $claim->method('getPartner')->willReturn($partner);

        return $claim;
    }
}
