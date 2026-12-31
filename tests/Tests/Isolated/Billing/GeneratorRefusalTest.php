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
use OpenEMR\Billing\BillingProcessor\BillingClaimBatch;
use OpenEMR\Billing\BillingProcessor\BillingProcessor;
use OpenEMR\Billing\BillingProcessor\Tasks\AbstractGenerator;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHCFA;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorHcfaPdf;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12;
use OpenEMR\Billing\BillingProcessor\Tasks\GeneratorX12Direct;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class GeneratorRefusalTest extends TestCase
{
    private string $site;
    private mixed $previousSite;
    private bool $previousTranslation;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/claim-refusal-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->site . '/documents/edi');
        $globals = OEGlobalsBag::getInstance();
        $this->previousSite = $globals->get('OE_SITE_DIR');
        $globals->set('OE_SITE_DIR', $this->site);
        // There is no database here to translate from.
        $this->previousTranslation = $globals->getBoolean('disable_translation');
        $globals->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('OE_SITE_DIR', $this->previousSite);
        OEGlobalsBag::getInstance()->set('disable_translation', $this->previousTranslation);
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

    public function testClaimsOfTwoPartnersAreRefusedByName(): void
    {
        $generator = new class (BillingProcessor::NORMAL) extends GeneratorX12 {
            protected function partnerRecords(): array
            {
                return [['id' => '1', 'name' => 'First Partner'], ['id' => '2', 'name' => 'Second Partner']];
            }
        };

        $reason = $generator->refusalReason([$this->claim('1'), $this->claim('2')]);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('First Partner, Second Partner', $reason);
    }

    /**
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unsetDirectories(): array
    {
        return [
            'never set' => [null],
            'cleared' => [''],
        ];
    }

    #[DataProvider('unsetDirectories')]
    public function testAPartnerWithoutALocalDirectoryUsesTheEdiDirectory(?string $directory): void
    {
        $generator = new class (BillingProcessor::NORMAL) extends GeneratorX12Direct {
            public ?string $directory = null;

            protected function partnerRecords(): array
            {
                return [['id' => '1', 'name' => 'First Partner', 'x12_sftp_local_dir' => $this->directory]];
            }
        };
        $generator->directory = $directory;

        $this->assertNull($generator->refusalReason([$this->claim('1')]));

        (new Filesystem())->remove($this->site . '/documents/edi');

        $this->assertNotNull($generator->refusalReason([$this->claim('1')]));
    }

    public function testAPartlyWrittenBatchFileIsAFailure(): void
    {
        $batch = new BillingClaimBatch('.txt', ['claims' => [(object) ['action' => 'validate']]]);
        // Set the content directly: append_claim() only takes a complete X12 envelope.
        (new \ReflectionProperty(BillingClaimBatch::class, 'bat_content'))->setValue($batch, "PROBE~\n");
        $this->assertTrue($batch->write_batch_file());

        $wrapper = new class {
            /** @var resource|null */
            public $context;
            private bool $written = false;

            public function stream_open(): bool
            {
                return true;
            }

            // Takes a few bytes once, then nothing, as a full disk does.
            public function stream_write(string $data): int
            {
                $taken = $this->written ? 0 : min(3, strlen($data));
                $this->written = true;

                return $taken;
            }
        };
        stream_wrapper_register('shortwrite', $wrapper::class);
        try {
            $batch->setBatFiledir('shortwrite://edi');
            $this->assertFalse($batch->write_batch_file());
        } finally {
            stream_wrapper_unregister('shortwrite');
        }
    }

    private function claim(string $partner): BillingClaim
    {
        $claim = $this->createStub(BillingClaim::class);
        $claim->method('getPartner')->willReturn($partner);

        return $claim;
    }
}
